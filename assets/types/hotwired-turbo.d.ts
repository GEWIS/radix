// Turbo 8 is published without declarations.
declare module '@hotwired/turbo' {
    export function visit(
        location: string | URL,
        options?: { action?: 'advance' | 'replace' | 'restore'; frame?: string },
    ): void;
}
