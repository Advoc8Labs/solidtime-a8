import { describe, expect, it } from 'vitest';
import { commandPaletteShortcutLabel, isApplePlatform } from './platformShortcut';

describe('isApplePlatform', () => {
    it('detects Macs and iOS devices', () => {
        expect(isApplePlatform({ platform: 'MacIntel' })).toBe(true);
        expect(isApplePlatform({ userAgentData: { platform: 'macOS' } })).toBe(true);
        expect(isApplePlatform({ userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0)' })).toBe(
            true
        );
    });

    it('treats everything else as Ctrl platforms', () => {
        expect(isApplePlatform({ platform: 'Win32' })).toBe(false);
        expect(isApplePlatform({ userAgentData: { platform: 'Linux' } })).toBe(false);
        expect(isApplePlatform(undefined)).toBe(false);
    });
});

describe('commandPaletteShortcutLabel', () => {
    it('shows the platform key', () => {
        expect(commandPaletteShortcutLabel(true)).toBe('⌘K');
        expect(commandPaletteShortcutLabel(false)).toBe('Ctrl+K');
    });
});
