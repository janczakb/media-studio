<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Activity;

use Illuminate\Support\Facades\DB;
use UseFlex\MediaStudio\Identity\Principal;

final class GovernanceAudit
{
    public const EVENTS = ['access.revoked', 'workspace.capacity_updated', 'rendition.requeued', 'rendition.batch_started', 'extraction.requeued', 'member.added', 'member.role_changed', 'member.removed', 'review.decided', 'review.published', 'asset.rights_changed', 'portal.updated', 'group.saved', 'group.deleted', 'template.applied', 'invitation.issued', 'invitation.revoked', 'invitation.accepted'];

    public function record(object $workspace, Principal $actor, string $operation, string $subjectType, string $subjectId, array $changes): void
    {
        DB::table('fms_governance_audit')->insert([
            'workspace_public_id' => $workspace->public_id,
            'operation' => $operation,
            'actor_type' => $actor->type,
            'actor_id' => $actor->id,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'changes' => json_encode($changes, JSON_THROW_ON_ERROR),
            'occurred_at' => now()->utc(),
        ]);
    }
}
