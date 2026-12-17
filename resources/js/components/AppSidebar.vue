<script setup lang="ts">
import NavMain from '@/components/NavMain.vue';
import NavUser from '@/components/NavUser.vue';
import { Sidebar, SidebarContent, SidebarFooter, SidebarHeader, SidebarMenu, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { type NavItem, type SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/vue3';
import { Ban, ChefHat, ClipboardCheck, Contact, Inbox, Landmark, LayoutGrid, QrCode, Tablet, Timer, Users, UtensilsCrossed } from 'lucide-vue-next';
import { computed } from 'vue';
import AppLogo from './AppLogo.vue';

const page = usePage<SharedData>();

const mainNavItems = computed<NavItem[]>(() => [
    { title: 'Hari ini', href: '/dashboard', icon: LayoutGrid },
    // How many inputs wait for a decision (shared by HandleInertiaRequests for roles that decide).
    { title: 'Persetujuan', href: '/persetujuan', icon: Inbox, badge: page.props.heldCount ?? undefined },
    { title: 'Laporan shift', href: '/shift', icon: ClipboardCheck },
    { title: 'Layanan meja', href: '/layanan', icon: Timer },
    { title: 'Pembatalan', href: '/pembatalan', icon: Ban },
    { title: 'Pelanggan', href: '/pelanggan', icon: Contact },
    { title: 'Keuangan', href: '/keuangan', icon: Landmark },
    { title: 'Resep & food cost', href: '/resep', icon: ChefHat },
    { title: 'Menu', href: '/menu', icon: UtensilsCrossed },
    { title: 'Meja & QR', href: '/meja', icon: QrCode },
    { title: 'Perangkat', href: '/perangkat', icon: Tablet },
    { title: 'Staf', href: '/staf-outlet', icon: Users },
]);
</script>

<template>
    <Sidebar collapsible="icon" variant="inset">
        <SidebarHeader>
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton size="lg" as-child>
                        <Link :href="route('dashboard')">
                            <AppLogo />
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarHeader>

        <SidebarContent>
            <NavMain :items="mainNavItems" />
        </SidebarContent>

        <SidebarFooter>
            <NavUser />
        </SidebarFooter>
    </Sidebar>
    <slot />
</template>
