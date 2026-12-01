import { router } from '@inertiajs/react';
import { useSyncExternalStore } from 'react';

export type ResolvedAppearance = 'light' | 'dark';
export type Appearance = ResolvedAppearance | 'system';

export type UseAppearanceReturn = {
    readonly appearance: Appearance;
    readonly resolvedAppearance: ResolvedAppearance;
    readonly updateAppearance: (mode: Appearance) => void;
};

const listeners = new Set<() => void>();
let currentAppearance: Appearance = 'light';
let isPublicPortalScope = false;
let initialized = false;

const prefersDark = (): boolean => {
    if (typeof window === 'undefined') {
        return false;
    }

    return window.matchMedia('(prefers-color-scheme: dark)').matches;
};

const setCookie = (name: string, value: string, days = 365): void => {
    if (typeof document === 'undefined') {
        return;
    }

    const maxAge = days * 24 * 60 * 60;
    document.cookie = `${name}=${value};path=/;max-age=${maxAge};SameSite=Lax`;
};

const getStoredAppearance = (): Appearance => {
    if (typeof window === 'undefined') {
        return 'light';
    }

    const stored = localStorage.getItem('appearance');
    if (stored === 'light' || stored === 'dark' || stored === 'system') {
        return stored;
    }

    return 'light';
};

const isDarkMode = (appearance: Appearance): boolean => {
    return appearance === 'dark' || (appearance === 'system' && prefersDark());
};

const applyTheme = (): void => {
    if (typeof document === 'undefined') {
        return;
    }

    if (!isPublicPortalScope) {
        document.documentElement.classList.remove('dark');
        document.documentElement.style.colorScheme = 'light';
        return;
    }

    const isDark = isDarkMode(currentAppearance);
    document.documentElement.classList.toggle('dark', isDark);
    document.documentElement.style.colorScheme = isDark ? 'dark' : 'light';
};

const subscribe = (callback: () => void) => {
    listeners.add(callback);

    return () => listeners.delete(callback);
};

const notify = (): void => listeners.forEach((listener) => listener());

const mediaQuery = (): MediaQueryList | null => {
    if (typeof window === 'undefined') {
        return null;
    }

    return window.matchMedia('(prefers-color-scheme: dark)');
};

const handleSystemThemeChange = (): void => {
    applyTheme();
    notify();
};

export function setPublicPortalAppearanceScope(active: boolean): void {
    if (isPublicPortalScope === active) {
        applyTheme();
        return;
    }

    isPublicPortalScope = active;
    applyTheme();
    notify();
}

export function initializeTheme(): void {
    if (typeof window === 'undefined') {
        return;
    }

    if (!localStorage.getItem('appearance')) {
        localStorage.setItem('appearance', 'light');
        setCookie('appearance', 'light');
    }

    currentAppearance = getStoredAppearance();
    isPublicPortalScope = window.location.pathname === '/';
    applyTheme();

    if (!initialized) {
        initialized = true;
        mediaQuery()?.addEventListener('change', handleSystemThemeChange);
        router.on('navigate', (event) => {
            setPublicPortalAppearanceScope(
                event.detail.page.component === 'welcome',
            );
        });
    }
}

const getAppearanceSnapshot = (): Appearance =>
    isPublicPortalScope ? currentAppearance : 'light';

const getResolvedSnapshot = (): ResolvedAppearance =>
    isPublicPortalScope && isDarkMode(currentAppearance) ? 'dark' : 'light';

const getServerSnapshot = (): 'light' => 'light';

const updateAppearance = (mode: Appearance): void => {
    if (!isPublicPortalScope) {
        applyTheme();
        return;
    }

    currentAppearance = mode;
    localStorage.setItem('appearance', mode);
    setCookie('appearance', mode);
    applyTheme();
    notify();
};

export function useAppearance(): UseAppearanceReturn {
    const appearance: Appearance = useSyncExternalStore(
        subscribe,
        getAppearanceSnapshot,
        getServerSnapshot,
    );

    const resolvedAppearance: ResolvedAppearance = useSyncExternalStore(
        subscribe,
        getResolvedSnapshot,
        getServerSnapshot,
    );

    return { appearance, resolvedAppearance, updateAppearance } as const;
}
