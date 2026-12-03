<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Sharing;

use Illuminate\Validation\ValidationException;
use UseFlex\MediaStudio\Uploads\AcceptedFiles;

final class GuestUploadPolicy
{
    public static function rules(): array
    {
        return [
            'uploadPolicy' => ['sometimes', 'nullable', 'array:maxFileMiB,extensions,allowFolders'],
            'uploadPolicy.maxFileMiB' => ['nullable', 'integer', 'min:1', 'max:1048576'],
            'uploadPolicy.extensions' => ['nullable', 'array', 'list', 'min:1', 'max:512'],
            'uploadPolicy.extensions.*' => ['required', 'string', 'distinct:strict', 'regex:/\A[a-z0-9][a-z0-9+_-]{0,31}\z/'],
            'uploadPolicy.allowFolders' => ['sometimes', 'boolean'],
        ];
    }

    public static function validateWorkspaceExtensions(object $workspace, ?array $policy): void
    {
        $extensions = $policy['extensions'] ?? null;
        if ($extensions === null) {
            return;
        }

        $choices = array_fill_keys(AcceptedFiles::extensions($workspace), true);
        $errors = [];
        foreach ($extensions as $index => $extension) {
            if (! is_string($extension) || ! isset($choices[$extension])) {
                $errors['uploadPolicy.extensions.'.$index] = __('media-studio::pages.guest_extension_not_allowed', ['extension' => is_string($extension) ? $extension : '']);
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    public static function settings(object $share): ?array
    {
        return json_decode($share->guest_upload_policy ?? 'null', true, flags: JSON_THROW_ON_ERROR);
    }

    public static function maxBytes(object $share): int
    {
        return min(
            max(1, (int) config('media-studio.sharing.guest_upload_max_kilobytes', 25600)) * 1024,
            (int) (self::settings($share)['maxFileMiB'] ?? 1048576) * 1048576,
        );
    }

    public static function extensions(object $share, object $workspace): array
    {
        $extensions = AcceptedFiles::extensions($workspace);

        return array_values(array_intersect($extensions, self::settings($share)['extensions'] ?? $extensions));
    }

    public static function assertName(object $share, object $workspace, string $name): void
    {
        abort_unless(in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::extensions($share, $workspace), true), 422, 'This file type is not accepted by this link.');
    }
}
