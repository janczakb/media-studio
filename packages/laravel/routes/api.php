<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use UseFlex\MediaStudio\ApplicationFiles\ApplicationFilesController;
use UseFlex\MediaStudio\Http\WorkspacesController;
use UseFlex\MediaStudio\Http\FolderNavigationController;
use UseFlex\MediaStudio\Http\FileOperationsController;
use UseFlex\MediaStudio\Http\FileDeliveryController;
use UseFlex\MediaStudio\Http\AdministrationJobsController;
use UseFlex\MediaStudio\Http\AdministrationAuditController;
use UseFlex\MediaStudio\Http\AdministrationAccessController;
use UseFlex\MediaStudio\Http\AdministrationController;
use UseFlex\MediaStudio\Http\AiController;
use UseFlex\MediaStudio\Http\AiLabelsController;
use UseFlex\MediaStudio\Http\ArchiveController;
use UseFlex\MediaStudio\Http\CommentsController;
use UseFlex\MediaStudio\Http\MemberInvitationsController;
use UseFlex\MediaStudio\Http\NotesController;
use UseFlex\MediaStudio\Http\SettingsController;
use UseFlex\MediaStudio\Http\SourceImportsController;
use UseFlex\MediaStudio\Http\StudioController;
use UseFlex\MediaStudio\Http\VideoEditsController;
use UseFlex\MediaStudio\Http\WorkspaceMembersController;
use UseFlex\MediaStudio\Integrations\IntegrationsController;
use UseFlex\MediaStudio\Integrations\Slack\SlackController;
use UseFlex\MediaStudio\Integrations\Slack\SlackOAuthController;
use UseFlex\MediaStudio\Search\SearchController;
use UseFlex\MediaStudio\Workspaces\WorkspaceOperationsController;

Route::get('workspaces/{workspace}/ai/labels', [AiLabelsController::class, 'index'])->whereUlid('workspace');
Route::patch('workspaces/{workspace}/ai/labels/{label}', [AiLabelsController::class, 'update'])->whereUlid('workspace')->whereNumber('label');
Route::get('workspaces/{workspace}/integrations', [IntegrationsController::class, 'show'])->whereUlid('workspace');
Route::post('workspaces/{workspace}/integrations/slack/oauth', [SlackOAuthController::class, 'start'])->whereUlid('workspace')->middleware('throttle:10,1');
Route::put('workspaces/{workspace}/integrations/slack', [SlackController::class, 'save'])->whereUlid('workspace');
Route::delete('workspaces/{workspace}/integrations/slack', [SlackController::class, 'disconnect'])->whereUlid('workspace');
Route::get('ai', [AiController::class, 'show']);
Route::prefix('administration')->middleware('throttle:30,1')->group(function (): void {
    Route::get('capabilities', [AdministrationController::class, 'capabilities']);
    Route::get('overview', [AdministrationController::class, 'overview']);
    Route::get('workspaces', [AdministrationController::class, 'workspaces']);
    Route::put('workspaces/{workspace}/limits', [AdministrationController::class, 'setWorkspaceLimits'])->whereUlid('workspace');
    Route::get('jobs', [AdministrationJobsController::class, 'jobs']);
    Route::post('jobs/renditions/{job}/retry', [AdministrationJobsController::class, 'retryRendition'])->where('job', '[1-9][0-9]{0,17}');
    Route::post('jobs/extraction/{version}/retry', [AdministrationJobsController::class, 'retryExtraction'])->whereUlid('version');
    Route::get('activity/export', [AdministrationAuditController::class, 'exportActivity']);
    Route::get('activity/events/{event}', [AdministrationAuditController::class, 'activityDetails'])->where('event', '[1-9][0-9]{0,17}');
    Route::get('activity', [AdministrationAuditController::class, 'activity']);
    Route::get('jobs/batches', [AdministrationJobsController::class, 'batches']);
    Route::get('jobs/batches/preview', [AdministrationJobsController::class, 'previewBatch']);
    Route::get('jobs/{kind}/{job}', [AdministrationJobsController::class, 'jobDetails'])->whereIn('kind', ['renditions', 'extraction']);
    Route::post('jobs/batches', [AdministrationJobsController::class, 'createBatch']);
    Route::get('trends', [AdministrationController::class, 'trends']);
    Route::get('ai-usage', [AdministrationController::class, 'aiUsage']);
    Route::post('storage/checks', [AdministrationController::class, 'checkStorage']);
    Route::get('reports/{report}', [AdministrationController::class, 'report'])->whereIn('report', ['health', 'storage', 'ai']);
    Route::get('access', [AdministrationAccessController::class, 'access']);
    Route::post('access/{kind}/{record}/revoke', [AdministrationAccessController::class, 'revoke'])->whereIn('kind', ['links', 'tokens', 'devices'])->whereUlid('record');
});
Route::get('application-files', [ApplicationFilesController::class, 'sources']);
Route::post('application-files/catalog/thumbnail-status', [ApplicationFilesController::class, 'thumbnailStatus']);
Route::get('application-files/catalog', [ApplicationFilesController::class, 'catalog']);
Route::get('application-files/catalog/entries/{entry}', [ApplicationFilesController::class, 'catalogDetails'])->whereUlid('entry');
Route::get('application-files/catalog/entries/{entry}/neighbors', [ApplicationFilesController::class, 'neighbors'])->whereUlid('entry');
Route::get('application-files/catalog/entries/{entry}/{variant}', [ApplicationFilesController::class, 'catalogContent'])->whereUlid('entry')->where('variant', 'original|thumbnail|preview|generated-thumbnail');
Route::get('application-files/{source}', [ApplicationFilesController::class, 'index'])->where('source', '[a-z0-9_-]{1,64}');
Route::get('application-files/{source}/entries/{entry}', [ApplicationFilesController::class, 'details'])->where('source', '[a-z0-9_-]{1,64}')->whereUlid('entry');
Route::get('application-files/{source}/entries/{entry}/{variant}', [ApplicationFilesController::class, 'content'])->where('source', '[a-z0-9_-]{1,64}')->whereUlid('entry')->where('variant', 'original|thumbnail|preview|generated-thumbnail');

Route::get('workspaces/{workspace}/settings', [SettingsController::class, 'show'])->whereUlid('workspace');
Route::patch('workspaces/{workspace}/settings', [SettingsController::class, 'update'])->whereUlid('workspace');
Route::get('workspaces', [WorkspacesController::class, 'workspaces'])->name('workspaces');
Route::get('workspaces/{workspace}/members', [WorkspaceMembersController::class, 'index'])->whereUlid('workspace');
Route::post('workspaces/{workspace}/members/{member}/remove', [WorkspaceMembersController::class, 'remove'])->whereUlid('workspace')->whereNumber('member');
Route::get('workspaces/{workspace}', [WorkspacesController::class, 'workspace'])->whereUlid('workspace');
Route::post('workspaces', [WorkspacesController::class, 'createWorkspace']);
Route::post('workspaces/{workspace}/references/resolve', [StudioController::class, 'references'])->whereUlid('workspace');
Route::post('workspaces/{workspace}/sources/spatie/{mount}/sync', [FileOperationsController::class, 'syncSpatie'])->whereUlid('workspace')->where('mount', '[A-Za-z0-9_-]{1,64}');
Route::get('workspaces/{workspace}/entries/{entry}/versions/{version}/content', [FileDeliveryController::class, 'content'])->whereUlid(['workspace', 'entry', 'version']);
Route::post('workspaces/{workspace}/entries/bulk', [FileOperationsController::class, 'bulk'])->whereUlid('workspace');
Route::get('workspaces/{workspace}/download', [ArchiveController::class, 'download'])->whereUlid('workspace');
Route::post('workspaces/{workspace}/archive-jobs', [ArchiveController::class, 'create'])->whereUlid('workspace');
Route::get('workspaces/{workspace}/archive-jobs', [ArchiveController::class, 'index'])->whereUlid('workspace');
Route::get('workspaces/{workspace}/archive-jobs/{job}', [ArchiveController::class, 'status'])->whereUlid(['workspace', 'job']);
Route::get('workspaces/{workspace}/archive-jobs/{job}/result', [ArchiveController::class, 'result'])->whereUlid(['workspace', 'job']);
Route::put('workspaces/{workspace}/entries/{entry}/star', [StudioController::class, 'star'])->whereUlid(['workspace', 'entry']);
Route::post('workspaces/{workspace}/entries/{entry}/visit', [StudioController::class, 'visit'])->whereUlid(['workspace', 'entry']);
Route::post('workspaces/{workspace}/entries/status', [StudioController::class, 'status'])->whereUlid('workspace');
Route::get('workspaces/{workspace}/tags', [StudioController::class, 'tagDirectory'])->whereUlid('workspace');
Route::get('workspaces/{workspace}/library-search', [StudioController::class, 'librarySearch'])->whereUlid('workspace');
Route::get('workspaces/{workspace}/filter-options', [StudioController::class, 'filterOptions'])->whereUlid('workspace');
Route::patch('workspaces/{workspace}/entries/{entry}/tags', [FileOperationsController::class, 'replaceTags'])->whereUlid(['workspace', 'entry']);
Route::get('workspaces/{workspace}/entries', [StudioController::class, 'browse'])->whereUlid('workspace');
Route::post('workspaces/{workspace}/folder-templates/apply', [FolderNavigationController::class, 'applyFolderTemplate'])->whereUlid('workspace');
Route::post('workspaces/{workspace}/folders/resolve', [FolderNavigationController::class, 'resolveFolders'])->whereUlid('workspace');
Route::get('workspaces/{workspace}/entries/{entry}/neighbors', [StudioController::class, 'neighbors'])->whereUlid(['workspace', 'entry']);
Route::post('workspaces/{workspace}/folders', [FolderNavigationController::class, 'createFolder'])->whereUlid('workspace');
Route::post('workspaces/{workspace}/uploads', [FileOperationsController::class, 'upload'])->whereUlid('workspace');
Route::post('workspaces/{workspace}/entries/{entry}/replace-file', [FileOperationsController::class, 'replaceFile'])->whereUlid(['workspace', 'entry'])->middleware('throttle:30,1');
Route::post('workspaces/{workspace}/entries/{entry}/duplicate-file', [FileOperationsController::class, 'duplicateFile'])->whereUlid(['workspace', 'entry'])->middleware('throttle:30,1');
Route::post('workspaces/{workspace}/entries/{entry}/optimize', [FileOperationsController::class, 'optimize'])->whereUlid(['workspace', 'entry']);
Route::get('workspaces/{workspace}/entries/{entry}', [StudioController::class, 'details'])->whereUlid(['workspace', 'entry']);
Route::patch('workspaces/{workspace}/entries/{entry}', [FileOperationsController::class, 'update'])->whereUlid(['workspace', 'entry']);
Route::post('workspaces/{workspace}/entries/{entry}/trash', [FileOperationsController::class, 'trash'])->whereUlid(['workspace', 'entry']);
Route::post('workspaces/{workspace}/entries/{entry}/restore', [FileOperationsController::class, 'restore'])->whereUlid(['workspace', 'entry']);
Route::get('workspaces/{workspace}/entries/{entry}/versions/{version}/renditions/{preset}', [FileDeliveryController::class, 'rendition'])->whereUlid(['workspace', 'entry', 'version'])->where('preset', '[a-zA-Z][a-zA-Z0-9_-]{0,63}');
Route::get('workspaces/{workspace}/entries/{entry}/preview', [FileDeliveryController::class, 'preview'])->whereUlid(['workspace', 'entry']);
Route::get('workspaces/{workspace}/entries/{entry}/trash-thumbnail', [FileDeliveryController::class, 'trashThumbnail'])->whereUlid(['workspace', 'entry']);
Route::get('workspaces/{workspace}/entries/{entry}/thumbnail', [FileDeliveryController::class, 'thumbnail'])->whereUlid(['workspace', 'entry']);
Route::get('workspaces/{workspace}/entries/{entry}/content', [FileDeliveryController::class, 'content'])->whereUlid(['workspace', 'entry']);

Route::get('workspaces/{workspace}/member-candidates', [WorkspaceMembersController::class, 'candidates'])->whereUlid('workspace')->middleware('throttle:60,1');
Route::post('workspaces/{workspace}/members', [WorkspaceMembersController::class, 'assign'])->whereUlid('workspace');
Route::patch('workspaces/{workspace}/members/{member}', [WorkspaceMembersController::class, 'update'])->whereUlid('workspace')->whereNumber('member');

Route::get('workspaces/{workspace}/invitations', [MemberInvitationsController::class, 'index'])->whereUlid('workspace');
Route::post('workspaces/{workspace}/invitations', [MemberInvitationsController::class, 'store'])->whereUlid('workspace')->middleware('throttle:10,1');
Route::post('workspaces/{workspace}/invitations/{invitation}/revoke', [MemberInvitationsController::class, 'revoke'])->whereUlid(['workspace', 'invitation']);

Route::delete('workspaces/{workspace}', [WorkspacesController::class, 'deleteWorkspace'])->whereUlid('workspace');
Route::patch('workspaces/{workspace}', [WorkspacesController::class, 'updateWorkspace'])->whereUlid('workspace');
Route::post('workspaces/{workspace}/make-default', [WorkspacesController::class, 'makeDefaultWorkspace'])->whereUlid('workspace');

Route::get('workspaces/{workspace}/notes/{entry}', [NotesController::class, 'show'])->whereUlid(['workspace', 'entry']);
Route::post('workspaces/{workspace}/notes', [NotesController::class, 'store'])->whereUlid('workspace')->middleware('throttle:60,1');
Route::patch('workspaces/{workspace}/notes/{entry}', [NotesController::class, 'update'])->whereUlid(['workspace', 'entry']);

Route::get('workspaces/{workspace}/entries/{entry}/video-edit', [VideoEditsController::class, 'show'])->whereUlid(['workspace', 'entry']);
Route::post('workspaces/{workspace}/entries/{entry}/video-edit', [VideoEditsController::class, 'store'])->whereUlid(['workspace', 'entry'])->middleware('throttle:10,1');

Route::get('workspaces/{workspace}/entries/{entry}/comments', [CommentsController::class, 'index'])->whereUlid(['workspace', 'entry']);
Route::get('workspaces/{workspace}/entries/{entry}/comment-mentions', [CommentsController::class, 'mentions'])->whereUlid(['workspace', 'entry'])->middleware('throttle:60,1');
Route::post('workspaces/{workspace}/entries/{entry}/comments', [CommentsController::class, 'store'])->whereUlid(['workspace', 'entry'])->middleware('throttle:30,1');
Route::patch('workspaces/{workspace}/entries/{entry}/comments/{comment}', [CommentsController::class, 'update'])->whereUlid(['workspace', 'entry', 'comment'])->middleware('throttle:60,1');

Route::get('workspaces/{workspace}/source-imports', [SourceImportsController::class, 'index'])->whereUlid('workspace');
Route::post('workspaces/{workspace}/source-imports', [SourceImportsController::class, 'store'])->whereUlid('workspace')->middleware('throttle:20,1');
Route::post('workspaces/{workspace}/source-imports/{run}/step', [SourceImportsController::class, 'step'])->whereUlid(['workspace', 'run'])->middleware('throttle:120,1');
Route::patch('workspaces/{workspace}/source-imports/{run}', [SourceImportsController::class, 'update'])->whereUlid(['workspace', 'run']);

Route::get('workspaces/{workspace}/search', [SearchController::class, 'index'])->whereUlid('workspace');

Route::post('workspaces/{workspace}/retirement', [WorkspaceOperationsController::class, 'store'])->whereUlid('workspace');
Route::get('workspace-operations/{operation}', [WorkspaceOperationsController::class, 'show'])->whereUlid('operation');
Route::post('workspace-operations/{operation}/retry', [WorkspaceOperationsController::class, 'retry'])->whereUlid('operation');

Route::get('workspaces/{workspace}/workspace-creation-candidates', [WorkspaceMembersController::class, 'creationCandidates'])->whereUlid('workspace')->middleware('throttle:60,1');

Route::get('workspaces/{workspace}/folders/{entry}/context', [FolderNavigationController::class, 'folderContext'])->whereUlid(['workspace', 'entry']);
Route::get('workspaces/{workspace}/folders/{entry}/ancestors', [FolderNavigationController::class, 'folderAncestors'])->whereUlid(['workspace', 'entry']);

Route::post('workspaces/{workspace}/navigation/operations/{operation}/undo', [FolderNavigationController::class, 'undoNavigation'])->whereUlid(['workspace', 'operation']);

Route::get('workspaces/{workspace}/navigation/changes', [FolderNavigationController::class, 'navigationChanges'])->whereUlid('workspace');

Route::get('workspaces/{workspace}/tree-operations/{operation}', [FolderNavigationController::class, 'treeOperation']);
Route::post('workspaces/{workspace}/tree-operations/{operation}/advance', [FolderNavigationController::class, 'advanceTreeOperation']);
Route::post('workspaces/{workspace}/tree-operations/{operation}/cancel', [FolderNavigationController::class, 'cancelTreeOperation']);
