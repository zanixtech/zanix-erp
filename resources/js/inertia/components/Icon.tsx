import {
    AcademicCapIcon,
    AdjustmentsHorizontalIcon,
    ArchiveBoxIcon,
    BanknotesIcon,
    BuildingOffice2Icon,
    ChartBarIcon,
    ClockIcon,
    CubeIcon,
    DocumentTextIcon,
    HashtagIcon,
    HomeIcon,
    LanguageIcon,
    PlayIcon,
    RectangleStackIcon,
    RocketLaunchIcon,
    ShoppingBagIcon,
    ShoppingCartIcon,
    Squares2X2Icon,
    TagIcon,
    TruckIcon,
    UserGroupIcon,
    UserIcon,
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
    'adjustments-horizontal': AdjustmentsHorizontalIcon,
    home: HomeIcon,
    clock: ClockIcon,
    user: UserIcon,
    'document-text': DocumentTextIcon,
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

/** Each module's own colour, the same in the sidebar and on All apps; anything else is grey. White reads on all of them. */
const COLOURS: Record<string, string> = {
    home: 'bg-zanix-wine',
    selling: 'bg-zanix-red',
    pos: 'bg-[#c2570c]',
    buying: 'bg-[#946200]',
    stock: 'bg-[#2e7d4f]',
    items: 'bg-[#a3307f]',
    accounting: 'bg-[#0f766e]',
    crm: 'bg-[#2563b8]',
    reports: 'bg-[#6d4bb8]',
};

/** An icon in white on its module's colour. */
export function IconTile({ name, module, size = 'small' }: { name: string | null; module?: string; size?: 'small' | 'large' }) {
    return (
        <span className={`grid shrink-0 place-items-center text-white ${size === 'large' ? 'size-10 rounded-[10px]' : 'size-[30px] rounded-lg'} ${COLOURS[module ?? ''] ?? 'bg-zanix-graphite'}`}>
            <Icon name={name} className={size === 'large' ? 'size-6' : 'size-[18px]'} />
        </span>
    );
}
