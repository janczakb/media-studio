import type {ReactNode} from 'react';
import type {Workspace} from '../../contracts';
import type {StudioView} from '../../studio-location';

export type StudioNavigationItem = 'library' | 'workspaces' | 'members' | 'shares' | 'notifications' | 'ai' | 'integrations' | 'administration';
export interface StudioPanelContext {
  view: StudioView;
  workspace: Workspace | null;
  locale:string;
  close: () => void;
  navigate: (view: StudioView) => void;
}
export interface StudioViewLayout {
  /** Omit to use the view's default panel. False removes it entirely. */
  panel?: false | 'library' | 'workspaces' | {
    id: string;
    label: string;
    render: (context: StudioPanelContext) => ReactNode;
  };
  panelWidth?: number;
  header?: boolean;
}
export type PickerLayout = 'compact' | 'folders' | 'workspaces';
export interface StudioLayoutOptions {
  /** Picker navigation preset. Compact preserves the existing modal layout. */
  picker?: PickerLayout;
  /** Disable the lazy folder tree in the standard library sidebar. */
  folderTree?: boolean;
  folderTreeOptions?: import('../../folders/FolderTreeClient').FolderTreeOptions;
  /** Presentation only. Server permissions still decide access. */
  navigation?: false | {items?: StudioNavigationItem[]};
  panelWidth?: number;
  views?: Partial<Record<StudioView, StudioViewLayout>>;
}

export function resolveViewLayout(view: StudioView, options?: StudioLayoutOptions, picker = false) {
  const configured = options?.views?.[view];
  const defaultPanel = ['ai', 'integrations', 'shares', 'notifications', 'members', 'administration'].includes(view) ? false : 'library';
  const width = configured?.panelWidth ?? options?.panelWidth ?? 248;
  return {
    panel: picker ? (options?.picker === 'folders' || options?.picker === 'workspaces' ? 'library' as const : false as const) : configured?.panel ?? defaultPanel,
    panelWidth: Number.isFinite(width) ? Math.max(200, Math.min(400, width)) : 248,
    header: configured?.header !== false,
    rail: !picker && options?.navigation !== false,
  };
}
