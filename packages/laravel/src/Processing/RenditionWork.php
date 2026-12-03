<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Processing;

use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use UseFlex\MediaStudio\Identity\Principal;

final class RenditionWork
{
    /** A later repair or configuration change can explicitly requeue these failures. */
    private const PERMANENT_FAILURES = [
        'source_changed', 'source_too_large', 'unsupported_dimensions', 'unsupported_image',
        'document_archive_invalid', 'document_archive_too_large', 'document_active_content',
        'document_external_content', 'document_format_unsupported',
    ];

    public const DISPATCH_LIMIT = 12;

    public static function isPermanent(string $failure): bool
    {
        return in_array($failure, self::PERMANENT_FAILURES, true);
    }

    public static function attemptLimit(): int
    {
        return max(1, (int) config('media-studio.processing.native.max_attempts', 3));
    }

    public static function eligible(Builder $query, DateTimeInterface $now, string $prefix = ''): Builder
    {
        return $query->where($prefix.'attempts', '<', self::attemptLimit())->where(function (Builder $states) use ($now, $prefix): void {
            $states->where($prefix.'state', 'queued')
                ->orWhere(fn (Builder $failed) => $failed->where($prefix.'state', 'failed')
                    ->where(fn (Builder $retryable) => $retryable->whereNull($prefix.'failure_code')
                        ->orWhereNotIn($prefix.'failure_code', self::PERMANENT_FAILURES)))
                ->orWhere(fn (Builder $expired) => $expired->where($prefix.'state', 'processing')
                    ->where($prefix.'lease_expires_at', '<=', $now));
        });
    }

    public static function forPrincipal(Builder $query, Principal $principal, bool $includeLegacy = true): Builder
    {
        return $query->where(function (Builder $scope) use ($principal, $includeLegacy): void {
            $scope->where(function (Builder $actor) use ($principal): void {
                $actor->where('principal_type', $principal->type)->where('principal_id', $principal->id);
                // Principal IDs are case-sensitive even on case-insensitive MySQL installations.
                if (in_array($actor->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                    $actor->whereRaw('CAST(principal_id AS BINARY) = CAST(? AS BINARY)', [$principal->id]);
                }
            });
            if ($includeLegacy) {
                $scope->orWhere(fn (Builder $legacy) => $legacy->whereNull('principal_type')->whereNull('principal_id'));
            }
        });
    }
}
