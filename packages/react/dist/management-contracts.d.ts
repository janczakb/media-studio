import type { BrowserPushTransport } from './browser-push';
import type { Entry } from './contracts';
export interface CursorPage<T> {
    items: T[];
    nextCursor: string | null;
    previousCursor?: string | null;
    hasMore: boolean;
}
export type ShareVisibility = 'share' | 'publish';
export type SharePermission = 'view' | 'comment' | 'edit';
export interface ShareAnalytics {
    visits: number;
    measuredVisits: number;
    averageSeconds: number | null;
    lastVisitedAt: string | null;
    points: {
        date: string;
        visits: number;
        averageSeconds?: number | null;
    }[];
    countries: {
        country: string;
        visits: number;
    }[];
}
export interface ShareUploadPolicy {
    allowFolders?: boolean;
    maxFileMiB?: number | null;
    extensions?: string[] | null;
}
export interface ShareRecord {
    visits30d?: number;
    lastVisitedAt?: string | null;
    visibility?: ShareVisibility;
    collectAnalytics?: boolean;
    allowIndexing?: boolean;
    allowCopy?: boolean;
    hasRecoverableUrl?: boolean;
    recipientEmail?: string | null;
    recipientPermission?: SharePermission | 'review' | null;
    reviewDecision?: 'pending' | 'approved' | 'changes_requested' | null;
    reviewVersionId?: string | null;
    reviewPublicationId?: string | null;
    id: string;
    title: string;
    kind: 'file' | 'folder' | 'selection';
    allowDownload: boolean;
    allowArchive?: boolean;
    allowUpload?: boolean;
    uploadPolicy?: ShareUploadPolicy | null;
    passwordProtected: boolean;
    expiresAt: string | null;
    revokedAt: string | null;
    createdAt: string;
    revision: number;
    entryCount: number;
    ownedByMe: boolean;
    canEdit?: boolean;
}
export interface ShareQuery {
    summary?: boolean;
    entry?: string;
    visibility?: ShareVisibility;
    audience?: 'link' | 'invite';
    status: 'active' | 'expired' | 'revoked' | 'all';
    kind: 'all' | 'file' | 'folder' | 'selection';
    mine: boolean;
}
export interface ShareCreate {
    recipientPermission?: SharePermission;
    visibility?: ShareVisibility;
    collectAnalytics?: boolean;
    allowIndexing?: boolean;
    allowCopy?: boolean;
    title: string;
    entryIds: string[];
    allowDownload: boolean;
    allowArchive?: boolean;
    allowUpload?: boolean;
    uploadPolicy?: ShareUploadPolicy | null;
    password?: string | null;
    expiresAt?: string | null;
}
export interface ShareUpdate {
    unpublish?: boolean;
    collectAnalytics?: boolean;
    allowIndexing?: boolean;
    allowCopy?: boolean;
    recipientPermission?: SharePermission | null;
    revision: number;
    title?: string;
    allowDownload?: boolean;
    allowArchive?: boolean;
    allowUpload?: boolean;
    uploadPolicy?: ShareUploadPolicy | null;
    revoked?: boolean;
    password?: string | null;
    expiresAt?: string | null;
}
export type ShareCreated = ShareRecord & {
    url: string;
};
export type SharePage = CursorPage<ShareRecord> & {
    canManage: boolean;
    clientReviews?: boolean;
    publishReviews?: boolean;
};
export interface TrashRecord {
    activityId?: string;
    id: string;
    name: string;
    kind: 'file' | 'folder';
    mediaType: string | null;
    thumbnailUrl?: string | null;
    size: number | null;
    revision: number;
    trashedAt: string | null;
    actor: {
        type: string;
        id: string;
    } | null;
    occurredAt: string;
    available?: boolean;
    canRestore?: boolean;
    purging?: boolean;
}
export interface TrashQuery {
    tab: 'all' | 'files' | 'folders' | 'restorations';
    actor: 'all' | 'me';
    after?: string;
}
export type TrashPage = CursorPage<TrashRecord> & {
    retention: {
        enabled: boolean;
        days: number;
    };
};
export interface StudioNotification {
    actor?: {
        name: string | null;
        avatarUrl: string | null;
    } | null;
    id: string;
    event: string;
    name: string;
    entryId: string | null;
    createdAt: string;
    readAt: string | null;
}
export interface StudioTag {
    id: string;
    label: string;
    locale?: string;
    type?: string;
    count?: number;
}
export interface GovernanceAuditEvent {
    id: string;
    operation: string;
    actor: {
        type: string;
        id: string;
    };
    subject: {
        type: string;
        id: string;
    };
    changes: Record<string, string | number | boolean | null>;
    occurredAt: string;
}
export type AdministrationJobState = 'queued' | 'processing' | 'failed' | 'completed';
export interface AdministrationCapabilities {
    canViewActivity: boolean;
    canViewSecurity?: boolean;
    canRevokeAccess?: boolean;
    canRetryRenditions?: boolean;
    canCheckStorage?: boolean;
    canManageLimits?: boolean;
    canExportAudit?: boolean;
}
export interface AdministrationOverview extends AdministrationCapabilities {
    generatedAt: string;
    workspaces: number;
    tenants: number;
    files: number;
    managedBytes: number;
    activeLinks: number;
    fileEvents24h: number;
    guestUploads24h: number;
    failedWorkspaces?: number;
    oldestQueuedAt?: string | null;
    jobs: Record<Exclude<AdministrationJobState, 'completed'>, number>;
    configuration: {
        search: boolean;
        quarantine: boolean;
        activity: boolean;
    };
}
export interface AdministrationWorkspace {
    id: string;
    name: string;
    kind: string;
    tenantType: string | null;
    tenantId: string | null;
    occurredAt: string;
    ownerId?: string | null;
    files?: number;
    managedBytes?: number;
    usages?: number;
    activeLinks?: number;
    runningUploads?: number;
    limitBytes?: number | null;
    warningPercent?: number | null;
}
export interface AdministrationJob {
    id: string;
    preset: string | null;
    state: AdministrationJobState;
    occurredAt: string;
    failureCode?: string | null;
    leaseExpired?: boolean;
    entryName?: string;
    workspaceName?: string;
    workspaceId?: string;
    attempts?: number | null;
    createdAt?: string;
    nativeState?: string;
    history?: {
        id: string;
        occurredAt: string;
        failureCode: string | null;
    }[];
}
export interface AdministrationEvent {
    id: string;
    stream?: 'governance' | 'files';
    workspaceId: string;
    operation: string;
    actorType: string;
    actorId: string;
    occurredAt: string;
}
export interface AdministrationReports {
    health: {
        missingMigrations: string[];
        schedulerHeartbeat: string | null;
        queueDriver: string | null;
        oldestQueuedAt: string | null;
        expiredLeases: number | null;
        verifiedRestore?: {
            verifiedAt: string;
            passed: boolean;
        } | null;
        probes?: null | {
            checkedAt: string;
            queue: ProbeStatus;
            storage: ProbeStatus;
            search: ProbeStatus;
            scanner: ProbeStatus;
            cache?: ProbeStatus;
            disks?: {
                disk: string;
                status: ProbeStatus;
            }[];
            queues?: {
                profile: string;
                connection: string;
                queue: string;
                status: ProbeStatus;
                size: number | null;
                workerEnabled: boolean;
                worker: {
                    checkedAt: string;
                    delaySeconds: number;
                } | null;
            }[];
        };
    };
    storage: {
        originals: number;
        versions: number;
        trash: number;
        renditions: number;
        resumable: number;
        checks?: {
            workspaceId: string;
            workspaceName: string;
            disk: string;
            updatedAt: string;
            phase: 'queued' | 'originals' | 'renditions' | 'listing' | 'listing_renditions' | 'complete';
            retrying?: boolean;
            checked: number;
            missing: number;
            unableToVerify: number;
            orphanCandidates: number | null;
            listedBytes: number | null;
        }[];
    };
    ai: {
        assistant: number | null;
        analysis: number | null;
        extraction: number | null;
        assistantByProvider: {
            workspaceId: string;
            provider: string;
            count: number;
        }[];
    };
}
type ProbeStatus = 'reachable' | 'unavailable' | 'unverified' | 'disabled';
export type AdministrationAccessKind = 'links' | 'tokens' | 'devices';
export interface AdministrationAccess {
    id: string;
    label: string;
    ownerId: string;
    workspaceId: string;
    expiresAt: string | null;
    lastUsedAt: string | null;
    usageMeasured?: boolean;
    status?: 'active' | 'expired' | 'revoked';
    revokedAt?: string | null;
    scopes?: string[];
}
export type AdministrationAiOperation = 'assistant' | 'ocr' | 'image_analysis' | 'video_analysis';
export interface AdministrationAiUsage {
    id: string;
    workspaceId: string;
    workspaceName: string;
    operation: AdministrationAiOperation;
    provider: string;
    model: string | null;
    budget?: {
        limit: number;
        consumed: number;
        warning: boolean;
    } | null;
    costEstimate?: {
        currency: string;
        amount: number;
    } | null;
    started: number;
    completed: number;
    failed: number;
    averageMs: number | null;
    measured: number;
    inputTokens: number | null;
    outputTokens: number | null;
}
export interface AdministrationRenditionBatch {
    id: string;
    state: 'running' | 'complete' | 'blocked';
    total: number;
    processed: number;
    completed: number;
    failed: number;
    skipped: number;
}
export interface AdministrationBatchPreview {
    workspace: string;
    eligible: number;
    sample: {
        name: string;
        id: string;
    }[];
    fingerprint: string;
}
export interface AdministrationTrend {
    day: string;
    at?: string;
    uploads: number | null;
    managedBytes: number | null;
    failedRenditions: number | null;
}
export interface AdministrationActivityFilters {
    stream: 'all' | 'governance' | 'files';
    workspaceId?: string | undefined;
    actorId?: string | undefined;
    actorType?: string | undefined;
    operation?: string | undefined;
    after?: string | undefined;
    before?: string | undefined;
}
export interface AdministrationEventDetails {
    subjectType: string;
    subjectId: string;
    changes: Record<string, string | number | null>;
}
export interface AdministrationTransport {
    setWorkspaceLimits?(id: string, data: {
        limitMiB: number | null;
        warningPercent: number | null;
    }, signal: AbortSignal): Promise<{
        limitBytes: number | null;
        warningPercent: number | null;
    }>;
    exportActivity?(filters: AdministrationActivityFilters, signal: AbortSignal): Promise<{
        items: AdministrationEvent[];
        truncated: boolean;
    }>;
    activityDetails?(id: string, signal: AbortSignal): Promise<AdministrationEventDetails>;
    previewBatch?(workspaceId: string, limit: number, signal: AbortSignal): Promise<AdministrationBatchPreview>;
    createBatch?(data: {
        workspaceId: string;
        limit: number;
        fingerprint: string;
        requestId: string;
    }, signal: AbortSignal): Promise<AdministrationRenditionBatch>;
    batches?(signal: AbortSignal): Promise<AdministrationRenditionBatch[]>;
    trends?(days: string, signal: AbortSignal): Promise<AdministrationTrend[]>;
    aiUsage?(filters: {
        days: string;
        workspaceId?: string | undefined;
        operation?: AdministrationAiOperation | undefined;
    }, cursor: string | null, signal: AbortSignal): Promise<CursorPage<AdministrationAiUsage>>;
    checkStorage?(workspaceId: string, signal: AbortSignal): Promise<{
        accepted: boolean;
    }>;
    capabilities?(signal: AbortSignal): Promise<AdministrationCapabilities>;
    jobDetails?(kind: 'renditions' | 'extraction', id: string, signal: AbortSignal): Promise<AdministrationJob>;
    retryExtraction?(id: string, signal: AbortSignal): Promise<{
        accepted: boolean;
    }>;
    retryRendition?(id: string, signal: AbortSignal): Promise<{
        accepted: boolean;
    }>;
    report?<K extends keyof AdministrationReports>(report: K, signal: AbortSignal): Promise<AdministrationReports[K]>;
    access?(filters: {
        kind: AdministrationAccessKind;
        owner?: string | undefined;
        expiring?: boolean;
        usedWithin?: string | undefined;
        workspaceId?: string | undefined;
        status?: 'active' | 'expired' | 'revoked';
        scope?: string | undefined;
    }, cursor: string | null, signal: AbortSignal): Promise<CursorPage<AdministrationAccess>>;
    revoke?(kind: AdministrationAccessKind, id: string, reason: string, signal: AbortSignal): Promise<{
        revoked: boolean;
    }>;
    overview(signal: AbortSignal): Promise<AdministrationOverview>;
    workspaces(cursor: string | null, signal: AbortSignal, filters?: {
        search?: string | undefined;
        tenant?: string | undefined;
        owner?: string | undefined;
    }): Promise<CursorPage<AdministrationWorkspace>>;
    jobs(state: AdministrationJobState, cursor: string | null, signal: AbortSignal, kind?: 'renditions' | 'extraction', filters?: {
        workspaceId?: string | undefined;
        failure?: string | undefined;
    }): Promise<CursorPage<AdministrationJob>>;
    activity(filters: AdministrationActivityFilters, cursor: string | null, signal: AbortSignal): Promise<CursorPage<AdministrationEvent>>;
}
export interface ManagementTransport {
    administration?: AdministrationTransport;
    governanceAudit?(workspace: string, cursor: string | null, signal: AbortSignal): Promise<CursorPage<GovernanceAuditEvent>>;
    browserPush?: BrowserPushTransport;
    inviteShare?(workspace: string, input: {
        title: string;
        entryIds: string[];
        emails: string[];
        permission: SharePermission | 'review';
        expiresAt?: string;
    }, signal: AbortSignal): Promise<{
        items: ShareRecord[];
        failed: string[];
    }>;
    publishReview?(workspace: string, id: string, signal: AbortSignal): Promise<ShareCreated>;
    shareUploadOptions?(workspace: string, signal: AbortSignal): Promise<{
        extensions: string[];
        categories?: Readonly<Record<string, string>>;
    }>;
    shareLink?(workspace: string, id: string, signal: AbortSignal): Promise<{
        url: string;
    }>;
    shareAnalytics?(workspace: string, id: string, days: 7 | 30 | 90, signal: AbortSignal): Promise<ShareAnalytics>;
    deleteShare?(workspace: string, id: string, revision: number, signal: AbortSignal): Promise<{
        deleted: boolean;
    }>;
    shares?(workspace: string, query: ShareQuery, cursor: string | null, signal: AbortSignal): Promise<SharePage>;
    createShare?(workspace: string, input: ShareCreate, signal: AbortSignal): Promise<ShareCreated>;
    updateShare?(workspace: string, id: string, input: ShareUpdate, signal: AbortSignal): Promise<ShareRecord>;
    rotateShare?(workspace: string, id: string, revision: number, signal: AbortSignal): Promise<ShareCreated>;
    trashReport?(workspace: string, query: TrashQuery, cursor: string | null, signal: AbortSignal): Promise<TrashPage>;
    restoreEntry?(workspace: string, id: string, revision: number, signal: AbortSignal): Promise<Entry>;
    readVisibleNotifications?(workspace: string, ids: string[], signal: AbortSignal): Promise<{
        updated: number;
        unreadCount: number;
    }>;
    notifications?(workspace: string, unread: boolean, cursor: string | null, signal: AbortSignal, limit?: number): Promise<CursorPage<StudioNotification> & {
        unreadCount?: number;
    }>;
    readNotification?(workspace: string, id: string, read: boolean, signal: AbortSignal): Promise<Pick<StudioNotification, 'id' | 'readAt'>>;
    readAllNotifications?(workspace: string, signal: AbortSignal): Promise<{
        updated: number;
        unreadCount?: number;
    }>;
    tags?(workspace: string, search: string, cursor: string | null, signal: AbortSignal): Promise<CursorPage<StudioTag>>;
}
export {};
