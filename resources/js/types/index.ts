import type { LucideIcon } from 'lucide-vue-next';

export interface Auth {
    user: User;
}

export interface BreadcrumbItem {
    title: string;
    href: string;
}

export interface NavItem {
    title: string;
    href: string;
    icon?: LucideIcon;
    isActive?: boolean;
    /** A count next to the menu item, e.g. inputs waiting for a decision. */
    badge?: number;
}

export interface SharedData {
    name: string;
    /** On staff pages: proof of the PIN sign-in, carried by inputs kept on the device (lib/outbox.ts). */
    staffPass?: string | null;
    /** Back office: inputs waiting for a decision; null for roles that do not decide. */
    heldCount?: number | null;
    quote: { message: string; author: string };
    auth: Auth;
    flash: {
        notice: string | null;
        pairing: { device: string; code: string; minutes: number } | null;
        pin?: { staff: string; outlet: string; pin: string } | null;
        saved?: string | null;
    };
    ziggy: {
        location: string;
        url: string;
        port: null | number;
        defaults: Record<string, unknown>;
        routes: Record<string, string>;
    };
}

export interface User {
    id: number;
    name: string;
    email: string;
    avatar?: string;
    email_verified_at: string | null;
    created_at: string;
    updated_at: string;
}

export type BreadcrumbItemType = BreadcrumbItem;
