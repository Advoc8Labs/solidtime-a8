/**
 * A8: keyboard shortcut labels that match the user's platform: ⌘K on a Mac, Ctrl+K elsewhere. The command
 * palette listens for both (CommandPaletteProvider).
 */
export function isApplePlatform(
    nav:
        | { platform?: string; userAgent?: string; userAgentData?: { platform?: string } }
        | undefined = typeof navigator !== 'undefined' ? navigator : undefined
): boolean {
    if (!nav) {
        return false;
    }
    const platform = nav.userAgentData?.platform || nav.platform || nav.userAgent || '';
    return /mac|iphone|ipad|ipod/i.test(platform);
}

export function commandPaletteShortcutLabel(apple: boolean = isApplePlatform()): string {
    return apple ? '⌘K' : 'Ctrl+K';
}
