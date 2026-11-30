<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Tests\Integrations;

use Aws\S3\S3Client;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Throwable;
use UseFlex\MediaStudio\Tests\TestCase;
use UseFlex\MediaStudio\Uploads\UploadScanner;

#[Group('studio-infrastructure')]
final class InfrastructureConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        if (! getenv('STUDIO_CI_MYSQL_PORT') || ! getenv('STUDIO_CI_S3_PORT')) {
            self::markTestSkipped('Set the ports of disposable MySQL and S3 test services.');
        }

        parent::setUp();
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('media-studio.workspaces.groups_enabled', true);
        $app['config']->set('database.connections.testing', [
            'driver' => 'mysql',
            'host' => '127.0.0.1',
            'port' => (int) getenv('STUDIO_CI_MYSQL_PORT'),
            'database' => 'studio_ci',
            'username' => 'studio',
            'password' => 'studio-test',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'strict' => true,
        ]);
    }

    public function test_concurrent_uploads_publish_one_original_through_mysql_and_s3(): void
    {
        self::assertTrue(function_exists('pcntl_fork'));
        $options = [
            'driver' => 's3',
            'endpoint' => 'http://127.0.0.1:'.(int) getenv('STUDIO_CI_S3_PORT'),
            'key' => 'studio-ci',
            'secret' => 'studio-ci-secret',
            'region' => 'us-east-1',
            'bucket' => 'studio-ci-'.bin2hex(random_bytes(12)),
            'use_path_style_endpoint' => true,
            'throw' => true,
        ];
        config(['filesystems.disks.studio-ci-s3' => $options, 'media-studio.storage.disk' => 'studio-ci-s3']);
        [$parent, $child] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $pid = null;
        $s3 = null;
        $bucketCreated = false;

        try {
            $workspace = $this->workspace();
            DB::purge('testing');
            $pid = pcntl_fork();
            self::assertNotSame(-1, $pid);
            if ($pid === 0) {
                fclose($parent);
                try {
                    stream_set_timeout($child, 20);
                    if (fgets($child) !== "start\n") {
                        throw new RuntimeException('The infrastructure test storage was not started.');
                    }
                    $this->app->instance(InfrastructureBarrierScanner::class, new InfrastructureBarrierScanner($child));
                    config()->set('media-studio.upload.quarantine.scanner', InfrastructureBarrierScanner::class);
                    $response = $this->upload($workspace);
                    fwrite($child, json_encode(['status' => $response->getStatusCode(), 'id' => $response->json('id')], JSON_THROW_ON_ERROR)."\n");
                    exit(0);
                } catch (Throwable $error) {
                    fwrite($child, json_encode(['error' => $error->getMessage()], JSON_THROW_ON_ERROR)."\n");
                    exit(1);
                }
            }

            fclose($child);
            stream_set_timeout($parent, 20);
            $s3 = new S3Client([
                'version' => 'latest', 'region' => $options['region'], 'endpoint' => $options['endpoint'],
                'use_path_style_endpoint' => true, 'credentials' => ['key' => $options['key'], 'secret' => $options['secret']],
            ]);
            $s3->createBucket(['Bucket' => $options['bucket']]);
            $bucketCreated = true;
            fwrite($parent, "start\n");
            self::assertSame("staged\n", fgets($parent));
            $this->assertDatabaseCount('fms_asset_versions', 0);
            $this->upload($workspace)->assertConflict();
            fwrite($parent, "finish\n");
            $result = json_decode((string) fgets($parent), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(201, $result['status'] ?? null, json_encode($result, JSON_THROW_ON_ERROR));
            $this->upload($workspace)->assertCreated()->assertJsonPath('id', $result['id']);
            $this->assertDatabaseCount('fms_asset_versions', 1);

            $version = DB::table('fms_asset_versions')->first();
            self::assertSame('Enterprise upload fixture', Storage::disk('studio-ci-s3')->get($version->object_key));
            self::assertCount(1, Storage::disk('studio-ci-s3')->allFiles());
        } finally {
            if (is_resource($child)) {
                fclose($child);
            }
            fclose($parent);
            if (is_int($pid) && $pid > 0) {
                pcntl_waitpid($pid, $status);
            }
            if ($bucketCreated) {
                foreach (Storage::disk('studio-ci-s3')->allFiles() as $object) {
                    Storage::disk('studio-ci-s3')->delete($object);
                }
                $s3->deleteBucket(['Bucket' => $options['bucket']]);
            }
        }
    }

    private function upload(string $workspace)
    {
        return $this->withHeader('Idempotency-Key', 'studio-infrastructure-duplicate')->postJson($this->url($workspace, 'uploads'), [
            'file' => UploadedFile::fake()->createWithContent('asset.txt', 'Enterprise upload fixture'),
        ]);
    }
}

final class InfrastructureBarrierScanner implements UploadScanner
{
    public function __construct(private mixed $barrier) {}

    public function isClean($stream, int $size, string $sha256): bool
    {
        stream_set_timeout($this->barrier, 20);
        fwrite($this->barrier, "staged\n");
        if (fgets($this->barrier) !== "finish\n") {
            throw new RuntimeException('The infrastructure test did not release the scan.');
        }

        return hash_equals($sha256, hash('sha256', stream_get_contents($stream)));
    }
}
