import {
    BanknotesIcon,
    BuildingOffice2Icon,
    ChartBarIcon,
    Cog6ToothIcon,
    CubeIcon,
    ShieldCheckIcon,
    ShoppingBagIcon,
    ShoppingCartIcon,
    Squares2X2Icon,
    TruckIcon,
    UserGroupIcon,
} from '@heroicons/react/24/outline';
import type { ComponentType, SVGProps } from 'react';

/** The sidebar's module icons (App\Navigation\SidebarLayout::MODULES), by Heroicon name. */
const ICONS: Record<string, ComponentType<SVGProps<SVGSVGElement>>> = {
    'shopping-bag': ShoppingBagIcon,
    'shopping-cart': ShoppingCartIcon,
    cube: CubeIcon,
    truck: TruckIcon,
    banknotes: BanknotesIcon,
    'user-group': UserGroupIcon,
    'chart-bar': ChartBarIcon,
    'building-office-2': BuildingOffice2Icon,
    'cog-6-tooth': Cog6ToothIcon,
    'shield-check': ShieldCheckIcon,
    'squares-2x2': Squares2X2Icon,
};

export default function Icon({ name, className }: { name: string | null; className?: string }) {
    const Svg = (name && ICONS[name]) || Squares2X2Icon;
    return <Svg className={className} aria-hidden="true" />;
}
