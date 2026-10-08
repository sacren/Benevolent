<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    Funnel,
    HandCoins,
    LayoutGrid,
    Send,
    UserCog,
    Users,
} from '@lucide/vue';
import { computed } from 'vue';
import AppLogo from '@/components/AppLogo.vue';
import NavMain from '@/components/NavMain.vue';
import NavUser from '@/components/NavUser.vue';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { usePermissions } from '@/composables/usePermissions';
import { dashboard } from '@/routes';
import { index as blasts } from '@/routes/blasts';
import { index as contributions } from '@/routes/contributions';
import { index as operators } from '@/routes/operators';
import { index as segments } from '@/routes/segments';
import { index as supporters } from '@/routes/supporters';
import type { NavItem } from '@/types';

const { can } = usePermissions();

const campaignNavItems: NavItem[] = [
    {
        title: 'Dashboard',
        href: dashboard(),
        icon: LayoutGrid,
    },
    {
        title: 'Supporters',
        href: supporters(),
        icon: Users,
    },
    {
        title: 'Blasts',
        href: blasts(),
        icon: Send,
    },
    {
        title: 'Segments',
        href: segments(),
        icon: Funnel,
    },
];

/*
 * Each offered only to somebody who may act on it. Hiding them is a courtesy
 * rather than the defence -- ContributionPolicy and OperatorPolicy refuse the
 * request whatever the sidebar rendered -- but a link that answers 403 to every
 * Staff operator who clicks it is a control the product should not have shown
 * them. The roster is where an Owner invites somebody from, so it replaces the
 * invitation form's own link.
 */
const mainNavItems = computed<NavItem[]>(() => [
    ...campaignNavItems,
    ...(can('record-contributions')
        ? [
              {
                  title: 'Contributions',
                  href: contributions(),
                  icon: HandCoins,
              },
          ]
        : []),
    ...(can('manage-operators')
        ? [
              {
                  title: 'Operators',
                  href: operators(),
                  icon: UserCog,
              },
          ]
        : []),
]);
</script>

<template>
    <Sidebar collapsible="icon" variant="inset">
        <SidebarHeader>
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton size="lg" as-child>
                        <Link :href="dashboard()">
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
