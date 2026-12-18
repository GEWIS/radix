// Bootstrap is loaded as a classic script (assets/js/bootstrap.bundle.min.js) and is reached through window.
interface BootstrapModal {
    show(relatedTarget?: Element): void;
    hide(): void;
}

interface BootstrapToast {
    show(): void;
}

interface Window {
    bootstrap: {
        Modal: {
            getInstance(element: Element): BootstrapModal | null;
            getOrCreateInstance(element: Element): BootstrapModal;
        };
        Toast: {
            getOrCreateInstance(element: Element): BootstrapToast;
        };
    };
}
