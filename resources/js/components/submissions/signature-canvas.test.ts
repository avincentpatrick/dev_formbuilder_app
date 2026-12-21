/**
 * M187 (`R-af2d278b`) — the signature pad's geometry: where a pointer lands on the pad, and what counts as a signature.
 *
 * M264 (`R-82eda4dc`) — and the typed signature's picture: where the name sits, that a long one still fits, and that
 * the saved picture waits for the handwriting face. happy-dom draws nothing, so the canvas is a recording fake: what is
 * held is what would be drawn. The real pixels are measured by `tests/e2e/signature-typed.spec.ts`.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { hasInk, inkLength, toPadPoint } from './signature-canvas';

const PAD = { left: 10, top: 20, width: 300, height: 100 };

describe('signature-canvas (M187)', () => {
    it('stores a point as a fraction of the pad, so a resized pad redraws the same signature', () => {
        expect(toPadPoint(160, 70, PAD)).toEqual({ x: 0.5, y: 0.5 });
    });

    it('keeps a stroke that runs off the pad on its edge', () => {
        expect(toPadPoint(-50, 500, PAD)).toEqual({ x: 0, y: 1 });
    });

    it('survives a pad that has not been laid out yet', () => {
        expect(toPadPoint(0, 0, { left: 0, top: 0, width: 0, height: 0 })).toEqual({ x: 0, y: 0 });
    });

    it('counts a vertical stroke a third as long as a horizontal one, because the pad is 3:1', () => {
        expect(inkLength([[{ x: 0, y: 0 }, { x: 0, y: 0.3 }]])).toBeCloseTo(0.1);
        expect(inkLength([[{ x: 0, y: 0 }, { x: 0.3, y: 0 }]])).toBeCloseTo(0.3);
    });

    it('does not take a tap or a dot for a signature', () => {
        expect(hasInk([])).toBe(false);
        expect(hasInk([[{ x: 0.4, y: 0.4 }]])).toBe(false);
        expect(hasInk([[{ x: 0.4, y: 0.4 }, { x: 0.405, y: 0.4 }]])).toBe(false);
        expect(hasInk([[{ x: 0.1, y: 0.5 }, { x: 0.6, y: 0.5 }]])).toBe(true);
    });
});

interface Call {
    op: string;
    args: unknown[];
    font: string;
}

/** A 2D context that records what is drawn; a glyph is half the font's size wide, so a width is predictable. */
function fakeContext(): { ctx: CanvasRenderingContext2D; calls: Call[] } {
    const calls: Call[] = [];
    const ctx = {
        font: '',
        fillStyle: '',
        textAlign: '',
        textBaseline: '',
        fillRect: (...args: unknown[]) => calls.push({ op: 'fillRect', args, font: ctx.font }),
        fillText: (...args: unknown[]) => calls.push({ op: 'fillText', args, font: ctx.font }),
        measureText: (text: string) => ({ width: text.length * parseFloat(ctx.font) * 0.5 }),
    };

    return { ctx: ctx as unknown as CanvasRenderingContext2D, calls };
}

/** The module fresh, so the face's one-time load starts again for each case. */
async function canvasModule(): Promise<typeof import('./signature-canvas')> {
    vi.resetModules();

    return import('./signature-canvas');
}

beforeEach(() => {
    vi.unstubAllGlobals();
});

afterEach(() => {
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    Reflect.deleteProperty(document, 'fonts');
});

describe('drawTypedName', () => {
    it('sets a short name on the guide line at its full size, in the handwriting face', async () => {
        const { drawTypedName, SIGNATURE_FONT_FAMILY } = await canvasModule();
        const { ctx, calls } = fakeContext();

        const size = drawTypedName(ctx, '  Ana  ', 900, 300);

        expect(size).toBe(126);
        const text = calls.find((c) => c.op === 'fillText')!;
        // Trimmed, 6% in from the left, on the line a quarter of the way up — where the pad's dashed guide is.
        expect(text.args).toEqual(['Ana', 54, 225]);
        expect(text.font).toBe(`126px "${SIGNATURE_FONT_FAMILY}", cursive`);
    });

    it('shrinks a long name until it fits between the ends of the line', async () => {
        const { drawTypedName } = await canvasModule();
        const { ctx, calls } = fakeContext();
        const name = 'Maria Concepcion Dela Cruz-Villanueva y Santos';

        const size = drawTypedName(ctx, name, 900, 300);

        expect(size).toBeLessThan(126);
        expect(name.length * size * 0.5).toBeLessThanOrEqual(900 * 0.88);
        expect(calls.find((c) => c.op === 'fillText')!.font.startsWith(`${size}px `)).toBe(true);
    });

    it('leaves blank paper for an empty name', async () => {
        const { drawTypedName } = await canvasModule();
        const { ctx, calls } = fakeContext();

        expect(drawTypedName(ctx, '   ', 900, 300)).toBe(0);
        expect(calls.map((c) => c.op)).toEqual(['fillRect']);
    });
});

describe('exportTypedPng', () => {
    /** A canvas the export draws into, and a face whose loading the case finishes by hand. */
    function stubBrowser(): { calls: Call[]; finishLoading: () => void; sources: unknown[]; added: unknown[] } {
        const { ctx, calls } = fakeContext();
        const sources: unknown[] = [];
        const added: unknown[] = [];
        let finishLoading: () => void = () => undefined;
        const loaded = new Promise<void>((resolve) => (finishLoading = resolve));

        vi.stubGlobal(
            'FontFace',
            class {
                constructor(_family: string, source: unknown) {
                    sources.push(source);
                }

                load(): Promise<void> {
                    return loaded;
                }
            },
        );
        Object.defineProperty(document, 'fonts', { value: { add: (face: unknown) => added.push(face) }, configurable: true });
        const createElement = document.createElement.bind(document);
        vi.spyOn(document, 'createElement').mockImplementation(((tag: string) =>
            tag === 'canvas'
                ? ({ width: 0, height: 0, getContext: () => ctx, toBlob: (done: (b: Blob) => void) => done(new Blob(['png'])) } as unknown as HTMLCanvasElement)
                : createElement(tag)) as typeof document.createElement);

        return { calls, finishLoading, sources, added };
    }

    it('waits for the bundled face before setting the name, and builds the face from its bytes, not a URL', async () => {
        const browser = stubBrowser();
        const { exportTypedPng } = await canvasModule();

        const saving = exportTypedPng('Ana Reyes');
        await Promise.resolve();
        await Promise.resolve();
        expect(browser.calls.some((c) => c.op === 'fillText')).toBe(false);

        browser.finishLoading();
        await expect(saving).resolves.toBeInstanceOf(Blob);

        expect(browser.calls.some((c) => c.op === 'fillText' && c.args[0] === 'Ana Reyes')).toBe(true);
        expect(browser.added).toHaveLength(1);
        // The woff2 itself: its signature is the four bytes "wOF2". A URL here would be a fetch a page's CSP could refuse.
        const source = browser.sources[0] as Uint8Array;
        expect(source).toBeInstanceOf(Uint8Array);
        expect(String.fromCharCode(...source.slice(0, 4))).toBe('wOF2');
    });

    it('still saves the name, in the browser’s own cursive, where the face cannot be loaded', async () => {
        const browser = stubBrowser();
        vi.stubGlobal('FontFace', undefined);
        const { exportTypedPng, loadSignatureFont } = await canvasModule();

        await expect(loadSignatureFont()).resolves.toBe(false);
        await expect(exportTypedPng('Ana Reyes')).resolves.toBeInstanceOf(Blob);
        expect(browser.calls.some((c) => c.op === 'fillText' && c.args[0] === 'Ana Reyes')).toBe(true);
    });
});
