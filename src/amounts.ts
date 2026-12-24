import { sizes, things, type Line, type Shares, type Sizes, type Thing } from './api';

export const isSize = (what: Thing): what is (typeof sizes)[number] => (sizes as readonly string[]).includes(what);

/** How far an arrow key goes, and how far Page up and Page down. */
export const step = (what: Thing): number => (what === 'memory' ? 64 : what === 'disk' ? 128 : 1);
export const leap = (what: Thing): number => (what === 'memory' ? 512 : what === 'disk' ? 1024 : what === 'cpu' ? 25 : 5);

const number = (value: number, locale: string) => new Intl.NumberFormat(locale, { maximumFractionDigits: value < 10 ? 2 : 1 }).format(value);

/** 1536 becomes "1.5 GB", 150 of the processor "150%", a count stays a number. */
export function amount(what: Thing, value: number, locale: string): string {
    if (what === 'cpu') return new Intl.NumberFormat(locale, { style: 'percent' }).format(value / 100);
    if (!isSize(what)) return number(value, locale);
    return value < 1024 ? `${number(value, locale)} MB` : value < 1024 * 1024 ? `${number(value / 1024, locale)} GB` : `${number(value / 1024 / 1024, locale)} TB`;
}

/** What the main server has when the parts have this. 0 of a size without a limit stays 0. */
export const left = (whole: Shares, parts: Shares[]): Shares =>
    Object.fromEntries(things.map((what) => [what, isSize(what) && whole[what] === 0 ? 0 : whole[what] - parts.reduce((sum, one) => sum + one[what], 0)])) as Shares;

/** The least a server can have of a thing: what the owner says, and never below what it holds already. */
export const least = (what: Thing, line: Pick<Line, 'least' | 'used'>): number => (isSize(what) ? line.least[what] : Math.max(what === 'ports' ? 1 : 0, line.used?.[what] ?? 0));

/** The most a part can have while the others keep theirs. The main server never goes below its own least. */
export function most(what: Thing, now: number, main: { has: Shares; line: Pick<Line, 'least' | 'used'> }, whole: Shares, end: Sizes): number {
    if (isSize(what) && whole[what] === 0) return Math.max(now, end[what]);
    const keep = isSize(what) ? main.line.least[what] : (main.line.used?.[what] ?? 0);
    return Math.max(now, now + main.has[what] - keep);
}

/** Moves in steps, but reaches both ends exactly. */
export function snap(what: Thing, value: number, low: number, high: number): number {
    if (value >= high) return high;
    if (value <= low) return low;
    const by = what === 'cpu' ? 5 : isSize(what) ? 64 : 1;
    return Math.min(high, Math.max(low, Math.round(value / by) * by));
}

/** What a new part starts with: a fair share, but nothing that does not fit. */
export function start(whole: Shares, main: Line, has: Shares, of: Sizes, end: Sizes, servers: number): Shares {
    const fair = (what: (typeof sizes)[number]): number => {
        const room = whole[what] === 0 ? end[what] : has[what] - main.least[what];
        const wish = whole[what] === 0 ? of[what] * 2 : Math.floor(whole[what] / (servers + 1));
        return Math.max(of[what], snap(what, Math.min(room, wish), 1, Math.max(1, room)));
    };
    const spare = (what: 'databases' | 'backups') => (has[what] - (main.used?.[what] ?? 0) > 1 ? 1 : 0);
    return { memory: fair('memory'), cpu: fair('cpu'), disk: fair('disk'), databases: spare('databases'), backups: spare('backups'), ports: 1 };
}

/** Whether another part of this egg fits at all. */
export const fits = (whole: Shares, main: Line, has: Shares, of: Sizes, onTop: boolean): boolean =>
    sizes.every((what) => whole[what] === 0 || has[what] - main.least[what] >= of[what]) && (onTop || has.ports - (main.used?.ports ?? 0) >= 1);
