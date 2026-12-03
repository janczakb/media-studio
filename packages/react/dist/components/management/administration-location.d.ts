declare const keys: readonly ["tab", "workspace", "state", "kind", "failure", "search", "tenant", "owner", "stream", "actor", "operation", "after", "before", "accessStatus", "used", "expiring", "days", "actorType", "scope"];
type Location = Partial<Record<typeof keys[number], string | undefined>>;
export declare function useAdministrationLocation(): readonly [Partial<Record<"state" | "actor" | "workspace" | "kind" | "days" | "search" | "tab" | "scope" | "owner" | "after" | "failure" | "operation" | "stream" | "before" | "expiring" | "actorType" | "tenant" | "accessStatus" | "used", string | undefined>>, (changes: Location, reset?: boolean) => void];
export type AdministrationLocation = ReturnType<typeof useAdministrationLocation>;
export {};
