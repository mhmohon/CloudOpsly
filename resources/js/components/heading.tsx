import { RevealText } from '@/components/reveal-text';

export default function Heading({
    title,
    description,
    variant = 'default',
}: {
    title: string;
    description?: string;
    variant?: 'default' | 'small';
}) {
    return (
        <header className={variant === 'small' ? '' : 'mb-8 space-y-1'}>
            <h2
                className={
                    variant === 'small'
                        ? 'mb-0.5 text-[15px] font-semibold'
                        : 'text-[26px] leading-tight font-semibold tracking-[-0.025em] md:text-[30px]'
                }
            >
                {variant === 'small' ? title : <RevealText text={title} />}
            </h2>
            {description && (
                <p className="text-sm text-muted-foreground">{description}</p>
            )}
        </header>
    );
}
