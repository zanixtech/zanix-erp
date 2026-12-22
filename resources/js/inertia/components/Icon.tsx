import {
    AcademicCapIcon,
    ArchiveBoxIcon,
    BanknotesIcon,
    BuildingOffice2Icon,
    ChartBarIcon,
    Cog6ToothIcon,
    CubeIcon,
    HashtagIcon,
    LanguageIcon,
    PlayIcon,
    RectangleStackIcon,
    RocketLaunchIcon,
    ShieldCheckIcon,
    ShoppingBagIcon,
    ShoppingCartIcon,
    Squares2X2Icon,
    TagIcon,
    TruckIcon,
    UserGroupIcon,
} from '@heroicons/react/24/outline';
import type { ComponentType, SVGProps } from 'react';

/** The sidebar's icons by Heroicon name: the ERP's modules (App\Navigation\SidebarLayout::MODULES) and the owner portal's screens. */
const ICONS: Record<string, ComponentType<SVGProps<SVGSVGElement>>> = {
    'shopping-bag': ShoppingBagIcon,
    'shopping-cart': ShoppingCartIcon,
    cube: CubeIcon,
    tag: TagIcon,
    truck: TruckIcon,
    banknotes: BanknotesIcon,
    'user-group': UserGroupIcon,
    'chart-bar': ChartBarIcon,
    'building-office-2': BuildingOffice2Icon,
    'cog-6-tooth': Cog6ToothIcon,
    'shield-check': ShieldCheckIcon,
    'squares-2x2': Squares2X2Icon,
    'rocket-launch': RocketLaunchIcon,
    'rectangle-stack': RectangleStackIcon,
    'archive-box': ArchiveBoxIcon,
    play: PlayIcon,
    'academic-cap': AcademicCapIcon,
    hashtag: HashtagIcon,
    language: LanguageIcon,
};

export default function Icon({
    name,
    className,
}: {
    name: string | null;
    className?: string;
}) {
    const Svg = (name && ICONS[name]) || Squares2X2Icon;
    return <Svg className={className} aria-hidden='true' />;
}
