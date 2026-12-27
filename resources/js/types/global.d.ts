export {};
declare module 'react' {
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            sidebarOpen: boolean;
            /** Running inside the Letter desktop app, not browser development. */
            desktopApp: boolean;
            /** Installed Letter version, for example "0.1.0". */
            version: string;
            [key: string]: unknown;
        };
    }
}
