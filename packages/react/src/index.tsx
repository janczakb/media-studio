import {createRoot, type Root} from 'react-dom/client';
import {MediaStudio} from './MediaStudio';
import type {StudioOptions} from './contracts';

export type {ApiAccessTransport,ApiAccessOverview,ApiTokenRecord,ApiUsagePoint} from './api-access';
export {MediaStudio} from './MediaStudio';
export type {OfficePreviewSettings,OfficePreviewFormat} from './office-preview-contract';
export type {PickerLayout, StudioLayoutOptions, StudioViewLayout, StudioPanelContext, StudioNavigationItem} from './components/layout/layout-config';
export type {StudioView} from './studio-location';
export {createManagementTransport} from './management-http';
export type {BrowserPushTransport, BrowserPushSettings, PushEvent} from './browser-push';
export type {ManagementTransport} from './management-contracts';
export {createHttpTransport, StudioHttpError} from './http';
export type {AiLabel, AiLabelPage, AiSearchPage, StudioOptions, PreviewAction, StudioTransport, Workspace, WorkspaceIdentity, Entry, EntryDetails, EntryTag, EntryTagInput, EntryTagsUpdate, EntryPage, BrowseQuery, BrowseFileType, BrowseCategory, BrowseFilters, BrowseSort, BrowseDirection, BrowseChoice, BrowseFilterExtension, BrowseExtensions, MediaReference, BulkEntry, BulkEntryRequest} from './contracts';

const instances = new WeakMap<HTMLElement, Root>();
export function mountMediaStudio(element: HTMLElement, options: StudioOptions): {destroy: () => void} {
  if (instances.has(element)) throw new Error('Media Studio is already mounted in this element.');
  const root = createRoot(element);
  instances.set(element, root);
  root.render(<MediaStudio {...options}/>);
  let destroyed = false;
  return {destroy: () => {
    if (destroyed) return;
    destroyed = true; root.unmount(); instances.delete(element);
  }};
}

export {createTransferQueue,createUploadTransport,TransferHttpError} from './uploads';
export type {TransferQueue,TransferItem,TransferSnapshot,TransferTransport,UploadPolicy,UploadSession} from './uploads';

export type {IntegrationOverview, IntegrationsTransport, SlackConnection, SlackSettings, SlackEvent} from './integrations';

export type {AssistantTransport,AssistantConfiguration,AssistantModel,AssistantThread,AssistantEvent} from './assistant/contracts';

export {mountStudioAuth} from './StudioAuth';

export type {StudioAuthOptions} from './StudioAuth';
export type {WorkspaceOperation} from './contracts';

export type {StudioLocalization,StudioLocaleCatalog,WorkspaceMessages,StudioNamespaces} from './workspace-i18n';

export {createImageViewport} from './image-preview/viewport';
export type {ImageViewportHandle,ImageViewportState,ImageViewportOptions,ImageViewportCommand} from './image-preview/viewport';
export type {ImagePreviewSettings} from './image-preview/contracts';

export type {FilePreviewHandle,PreviewPanel} from './preview-contract';
export type {LibrarySearchQuery, LibrarySearchMode, LibrarySearchPage, LibrarySearchResult, LibrarySearchTransport} from './search/contracts';
export {useLibrarySearch} from './search/useLibrarySearch';
export {LibrarySearch} from './search/LibrarySearch';
export type {LibrarySearchProps} from './search/LibrarySearch';

export {FolderTreeClient,createFolderTreeTransport} from './folders/FolderTreeClient';
export type {FolderSummary,FolderTreeRow,FolderTreeSnapshot} from './folders/FolderTreeClient';

export {FolderNavigationClient} from './folders/FolderNavigationClient';
export type {NavigationSnapshot} from './folders/FolderNavigationClient';
export type {FolderContext,NavigationFolder,AncestorPage,FolderNavigationTransport} from './folders/contracts';

export {NavigationSync} from './folders/NavigationSync';
export type {NavigationReceipt,NavigationChangePage} from './folders/contracts';

export type {FolderTreeOptions} from './folders/FolderTreeClient';

export type {TreeOperation,TreeOperationResult,TreeOperationTransport} from './tree-operations';

export {ShortcutRegistry,shortcutDefaults,normalizeShortcut,resolveShortcutBindings} from './shortcuts/registry';
export type {ShortcutOptions,ShortcutBindings,ShortcutCommand} from './shortcuts/registry';
