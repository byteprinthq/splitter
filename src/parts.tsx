import { Button, Input, Spinner } from '@pterodactyl/sdk';
import { useId, useState, type CSSProperties, type KeyboardEvent, type ReactNode } from 'react';
import { why, type State, type Thing } from './api';
import { amount, isSize, leap, snap, step } from './amounts';
import { useWords } from './words';

export const colour = (n: number) => ({ '--splitt-colour': `var(--splitt-${n === 0 ? 0 : ((n - 1) % 5) + 1})` }) as CSSProperties;

export function Pending({ error, again }: { error: unknown; again: () => void }) {
    const { t } = useWords();
    return error ? (
        <div className='splitt-problem splitt:flex splitt:flex-wrap splitt:items-center splitt:justify-between splitt:gap-4 splitt:py-6'>
            <p>{why(error)}</p>
            <Button onClick={again}>{t('again')}</Button>
        </div>
    ) : (
        <div className='splitt-loading splitt:flex splitt:justify-center splitt:py-16'>
            <Spinner />
        </div>
    );
}

export function Row({ id, label, help, wrong, children }: { id: string; label: ReactNode; help?: ReactNode; wrong?: string | null; children: ReactNode }) {
    return (
        <div className='splitt:space-y-1.5'>
            <label htmlFor={id} className='splitt:block splitt:text-sm splitt:font-medium'>
                {label}
            </label>
            {children}
            {wrong && (
                <p id={`${id}-wrong`} role='alert' className='splitt-wrong splitt:text-sm'>
                    {wrong}
                </p>
            )}
            {help && <p className='splitt:text-sm splitt:text-muted-foreground'>{help}</p>}
        </div>
    );
}

/** One number, with a slider for the hand and a field for the exact value. */
export function Amount({ what, value, low, high, used = 0, of, disabled, onChange }: { what: Thing; value: number; low: number; high: number; used?: number; of?: string; disabled?: boolean; onChange: (value: number) => void }) {
    const { t, locale } = useWords();
    const id = useId();
    // What is being typed; it counts once the field is left or Enter is pressed, so that "1" on the way to "1024" moves nothing.
    const [typed, setTyped] = useState<string | null>(null);
    // Said when a typed number was out of reach, because the field then shows another one.
    const [hint, setHint] = useState<string | null>(null);
    const bottom = Math.min(low, value);
    const top = Math.max(high, value);
    const take = () => {
        const next = Number.parseInt(typed ?? '', 10);
        if (typed !== null && Number.isFinite(next)) {
            const range = t('limited', { low: amount(what, bottom, locale), high: amount(what, top, locale) });
            setHint(next >= bottom && next <= top ? null : next < bottom && used > 0 && bottom === used ? `${t('limited_used', { count: used })} ${range}` : range);
            onChange(Math.min(top, Math.max(bottom, next)));
        }
        setTyped(null);
    };
    const keys = (event: KeyboardEvent<HTMLInputElement>) => {
        const flipped = getComputedStyle(event.currentTarget).direction === 'rtl' ? -1 : 1;
        const by = { ArrowUp: 1, ArrowDown: -1, ArrowRight: flipped, ArrowLeft: -flipped }[event.key];
        const far = { PageUp: 1, PageDown: -1 }[event.key];
        if (!by && !far) return;
        event.preventDefault();
        setHint(null);
        onChange(Math.min(top, Math.max(bottom, value + (by ?? 0) * step(what) + (far ?? 0) * leap(what))));
    };
    const name = of ? t('size_of', { what: t(what), name: of }) : t(what);

    return (
        <div className={`splitt-amount splitt-amount-${what} splitt:grid splitt:grid-cols-[minmax(0,1fr)_auto] splitt:items-center splitt:gap-x-4`}>
            <label htmlFor={id} className='splitt:text-sm splitt:font-medium'>
                {t(what)}
            </label>
            <p className='splitt:text-end splitt:text-sm splitt:text-muted-foreground'>{isSize(what) ? <bdi>{amount(what, value, locale)}</bdi> : null}</p>
            <input
                type='range'
                className='splitt-slider'
                style={{ '--splitt-fill': `${top === bottom ? 0 : ((value - bottom) / (top - bottom)) * 100}%` } as CSSProperties}
                aria-label={name}
                aria-valuetext={amount(what, value, locale)}
                aria-describedby={`${id}-steps`}
                min={bottom}
                max={top}
                step='any'
                value={value}
                disabled={disabled || top === bottom}
                onKeyDown={keys}
                onChange={(event) => {
                    setHint(null);
                    onChange(snap(what, Number(event.target.value), bottom, top));
                }}
            />
            <div className='splitt:flex splitt:w-28 splitt:items-center splitt:gap-2'>
                <Input
                    id={id}
                    inputMode='numeric'
                    dir='ltr'
                    className='splitt-number splitt:min-h-10 splitt:text-end'
                    value={typed ?? String(value)}
                    disabled={disabled || top === bottom}
                    onFocus={(event) => event.target.select()}
                    onChange={(event) => setTyped(event.target.value.replace(/[^\d]/g, '').slice(0, 10))}
                    onBlur={take}
                    onKeyDown={(event) => {
                        if (event.key === 'Enter') {
                            event.preventDefault();
                            take();
                        } else if (event.key === 'Escape' && typed !== null) {
                            event.stopPropagation();
                            setTyped(null);
                        }
                    }}
                />
                <span id={`${id}-steps`} className='splitt:sr-only'>
                    {t('steps', { small: amount(what, step(what), locale), large: amount(what, leap(what), locale) })}
                </span>
                <span className='splitt:w-6 splitt:shrink-0 splitt:text-sm splitt:text-muted-foreground'>{what === 'cpu' ? t('percent') : isSize(what) ? t('mb') : ''}</span>
            </div>
            <p role='status' className='splitt-hint splitt:col-span-2 splitt:text-sm'>
                {hint ?? (top === bottom && isSize(what) ? t('fixed', { size: amount(what, low, locale) }) : null)}
            </p>
        </div>
    );
}

/** A dot and a word for what a server does. */
export function Doing({ status, state }: { status: string | null; state: State | undefined }) {
    const { t } = useWords();
    const word =
        status === 'ending' ? 'ending'
        : status === 'moving' ? 'moving'
        : status === 'suspended' ? 'suspended'
        : status === 'installing' ? 'installing'
        : status === 'install_failed' || status === 'reinstall_failed' ? 'failed'
        : status === 'restoring_backup' ? 'restoring'
        : state === undefined ? null
        : state === null ? 'unknown'
        : ['running', 'starting', 'stopping'].includes(state.state) ? state.state
        : 'offline';
    if (!word) return <span className='splitt-doing splitt:text-sm splitt:text-muted-foreground'>…</span>;
    const tone = word === 'running' ? 'good' : ['failed', 'suspended'].includes(word) ? 'bad' : ['offline', 'unknown'].includes(word) ? 'quiet' : 'busy';
    return (
        <span className='splitt-doing splitt:inline-flex splitt:items-center splitt:gap-2 splitt:text-sm'>
            <span className={`splitt-dot splitt-dot-${tone}`} aria-hidden />
            {t(`state_${word}`)}
        </span>
    );
}

/** The heading of a dialog, in the direction of its language. */
export function Title({ children }: { children: ReactNode }) {
    const { dir } = useWords();
    return (
        <span dir={dir} className='splitt-title'>
            {children}
        </span>
    );
}
