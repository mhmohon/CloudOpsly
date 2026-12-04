import type { LucideIcon } from 'lucide-react';
import { Monitor, Moon, Sun } from 'lucide-react';
import type { HTMLAttributes } from 'react';
import type { Appearance } from '@/hooks/use-appearance';
import { useAppearance } from '@/hooks/use-appearance';
import { cn } from '@/lib/utils';

const choices: {
    value: Appearance;
    icon: LucideIcon;
    label: string;
    hint: string;
}[] = [
    { value: 'light', icon: Sun, label: 'Light', hint: 'Pale paper, dark ink' },
    {
        value: 'dark',
        icon: Moon,
        label: 'Dark',
        hint: 'Deep green-black, calm after hours',
    },
    {
        value: 'system',
        icon: Monitor,
        label: 'Match device',
        hint: 'Changes when your device does',
    },
];

/**
 * Three large choice cards, each with a small picture of the theme. The chosen one has a
 * lime ring. They are radio buttons underneath, so arrow keys move the choice.
 */
export default function AppearanceToggleTab({
    className = '',
    ...props
}: HTMLAttributes<HTMLDivElement>) {
    const { appearance, updateAppearance } = useAppearance();

    return (
        <div
            role="radiogroup"
            aria-label="Theme"
            className={cn('grid grid-cols-1 gap-3 sm:grid-cols-3', className)}
            {...props}
        >
            {choices.map(({ value, icon: Icon, label, hint }) => {
                const on = appearance === value;

                return (
                    <label
                        key={value}
                        className={cn(
                            'group relative flex cursor-pointer flex-col gap-3 rounded-[14px] border bg-secondary p-2.5 pb-3 transition-[transform,box-shadow,border-color] duration-300 ease-(--ease-out-soft) hover:-translate-y-0.5 hover:shadow-card-lg has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-ring',
                            on
                                ? 'border-lime shadow-[0_0_0_1px_var(--primary)]'
                                : 'hover:border-input',
                        )}
                    >
                        <input
                            type="radio"
                            name="appearance"
                            value={value}
                            checked={on}
                            onChange={() => updateAppearance(value)}
                            className="sr-only"
                        />
                        <ThemePreview theme={value} />
                        <span className="flex items-start gap-2 px-1">
                            <Icon
                                className={cn(
                                    'mt-0.5 size-4 shrink-0',
                                    on
                                        ? 'text-lime-text'
                                        : 'text-muted-foreground',
                                )}
                                aria-hidden
                            />
                            <span className="min-w-0">
                                <span className="block text-[14px] font-semibold">
                                    {label}
                                </span>
                                <span className="block text-[12.5px] text-muted-foreground">
                                    {hint}
                                </span>
                            </span>
                        </span>
                    </label>
                );
            })}
        </div>
    );
}

/**
 * A tiny page in the theme's own colours: a sidebar strip, a bar and a lime button. The
 * colours are fixed on purpose, so each card shows its theme whichever one is on.
 */
function ThemePreview({ theme }: Readonly<{ theme: Appearance }>) {
    const light = (
        <div className="flex h-full w-full bg-[#f3f4f1]">
            <div className="w-1/5 bg-[#e8e9e5]" />
            <div className="flex flex-1 flex-col justify-center gap-2 px-3">
                <div className="h-2.5 w-4/5 rounded-full bg-[#ffffff] shadow-[0_0_0_1px_#0000000f]" />
                <div className="h-2.5 w-2/5 rounded-full bg-[#4b6634]" />
            </div>
        </div>
    );
    const dark = (
        <div className="flex h-full w-full bg-[#121311]">
            <div className="w-1/5 bg-[#0d0e0c]" />
            <div className="flex flex-1 flex-col justify-center gap-2 px-3">
                <div className="h-2.5 w-4/5 rounded-full bg-[#282a26]" />
                <div className="h-2.5 w-2/5 rounded-full bg-[#9db586]" />
            </div>
        </div>
    );

    return (
        <span
            aria-hidden
            className="relative block h-16 overflow-hidden rounded-[10px] shadow-[inset_0_0_0_1px_var(--border)]"
        >
            {theme === 'light' && light}
            {theme === 'dark' && dark}
            {theme === 'system' && (
                <>
                    <span className="absolute inset-0">{dark}</span>
                    <span className="absolute inset-0 [clip-path:polygon(0_0,55%_0,35%_100%,0_100%)]">
                        {light}
                    </span>
                </>
            )}
        </span>
    );
}
