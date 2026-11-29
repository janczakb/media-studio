<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Tests\Filament;

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use UseFlex\MediaStudio\Access\TenantResolver;
use UseFlex\MediaStudio\Identity\Principal;
use UseFlex\MediaStudio\Identity\TenantIdentity;
use UseFlex\MediaStudio\Integrations\Filament\PickerLocationPreferences;
use UseFlex\MediaStudio\Tests\TestCase;

final class PickerLocationPreferencesTest extends TestCase
{
    public function test_preferences_use_configured_store_and_isolate_users_fields_and_scopes(): void
    {
        config(['cache.stores.picker-test' => ['driver' => 'array'], 'media-studio.cache.store' => 'picker-test', 'media-studio.cache.prefix' => 'custom']);
        $workspace = $this->workspace();
        $folder = $this->postJson($this->url($workspace, 'folders'), ['name' => 'Remember me'])->assertCreated()->json('id');
        $service = app(PickerLocationPreferences::class);
        $options = ['workspaceId' => $workspace];
        $location = ['workspaceId' => $workspace, 'folderId' => $folder];
        $service->write('gallery', $options, $location, 60);
        $this->assertSame($location, $service->read('gallery', $options));
        $this->assertNull($service->read('other-field', $options));
        $this->assertSame($location, $service->read('gallery', [...$options, 'pickerInitialSelection' => [['assetId' => 'different']], 'locale' => 'pl']));
        $this->assertNull($service->read('gallery', [...$options, 'pickerScopedFolder' => $folder]));
        Cache::store('array')->flush();
        $this->assertSame($location, $service->read('gallery', $options));
        $this->actingAs(new GenericUser(['id' => 'other-user']));
        $this->assertNull($service->read('gallery', $options));
        $this->actingAs(new GenericUser(['id' => 'member-uuid-001']));
        $this->travel(61)->seconds();
        $this->assertNull($service->read('gallery', $options));
    }

    public function test_deleted_folder_revoked_membership_and_outside_scope_cannot_be_restored(): void
    {
        $workspace = $this->workspace();
        $root = $this->postJson($this->url($workspace, 'folders'), ['name' => 'Allowed'])->assertCreated()->json('id');
        $folder = $this->postJson($this->url($workspace, 'folders'), ['name' => 'Child', 'parent' => $root])->assertCreated()->json('id');
        $options = ['workspaceId' => $workspace, 'pickerScopedFolder' => $root];
        $location = ['workspaceId' => $workspace, 'folderId' => $folder];
        $service = app(PickerLocationPreferences::class);
        $service->write('gallery', $options, $location, 60);
        $this->assertSame($location, $service->read('gallery', $options));
        DB::table('fms_entries')->where('public_id', $root)->update(['trashed_at' => now()]);
        $this->assertNull($service->read('gallery', $options));
        DB::table('fms_entries')->where('public_id', $root)->update(['trashed_at' => null]);
        $this->assertSame($location, $service->read('gallery', $options));
        DB::table('fms_memberships')->delete();
        $this->assertNull($service->read('gallery', $options));
    }

    public function test_tenant_context_is_part_of_the_preference_identity(): void
    {
        $resolver = new class implements TenantResolver
        {
            public ?TenantIdentity $active = null;

            public function current(Principal $principal): ?TenantIdentity
            {
                return $this->active;
            }

            public function allows(Principal $principal, TenantIdentity $tenant): bool
            {
                return true;
            }
        };
        app()->instance('picker-tenant', $resolver);
        config(['media-studio.tenancy.resolver' => 'picker-tenant']);
        $resolver->active = new TenantIdentity('company', 'one');
        $workspace = $this->workspace();
        $options = ['workspaceId' => $workspace];
        $location = ['workspaceId' => $workspace, 'folderId' => null];
        $service = app(PickerLocationPreferences::class);
        $service->write('gallery', $options, $location, 60);
        $this->assertSame($location, $service->read('gallery', $options));
        $resolver->active = new TenantIdentity('company', 'two');
        $this->assertNull($service->read('gallery', $options));
    }

    public function test_preferences_reject_an_out_of_scope_destination_before_writing(): void
    {
        $workspace = $this->workspace();
        $root = $this->postJson($this->url($workspace, 'folders'), ['name' => 'Allowed'])->assertCreated()->json('id');
        $this->expectException(ValidationException::class);
        app(PickerLocationPreferences::class)->write('gallery', ['workspaceId' => $workspace, 'pickerScopedFolder' => $root], ['workspaceId' => $workspace, 'folderId' => null], 60);
    }
}
