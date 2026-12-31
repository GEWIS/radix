declare module '@symfony/ux-live-component' {
    export const getComponent: typeof import('../../vendor/symfony/ux-live-component/assets/dist/live_controller').getComponent;
    export type Component = import('../../vendor/symfony/ux-live-component/assets/dist/live_controller').Component;
    export type ComponentHooks = import('../../vendor/symfony/ux-live-component/assets/dist/live_controller').ComponentHooks;
}
