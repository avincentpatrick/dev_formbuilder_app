import { afterEach, describe, expect, it, vi } from 'vitest';
import { AUTO_SCROLL_EDGE, AUTO_SCROLL_MAX_STEP, createEdgeAutoScroll, edgeScrollStep } from './dragAutoScroll';

/**
 * M263 (`R-480b2be5`) — the pane scrolls while a drag is held near its edge. Frames are run by hand, so each case says
 * exactly how many steps it took; a pane is a plain element with a rect and a scrollTop that stops at its end, which is
 * all the helper reads.
 */

let queued: FrameRequestCallback[] = [];

function stubFrames(): void {
    queued = [];
    vi.stubGlobal('requestAnimationFrame', (cb: FrameRequestCallback) => queued.push(cb));
    vi.stubGlobal('cancelAnimationFrame', (id: number) => {
        queued[id - 1] = () => undefined;
    });
}

/** Run the frames queued so far (not the ones they queue). */
function runFrame(): void {
    const now = queued;
    queued = [];
    now.forEach((cb) => cb(0));
}

function pane(height = 400, end = 1000): HTMLElement {
    const el = document.createElement('div');
    let top = 0;
    Object.defineProperty(el, 'scrollTop', {
        configurable: true,
        get: () => top,
        set: (v: number) => {
            top = Math.max(0, Math.min(v, end));
        },
    });
    el.getBoundingClientRect = () => ({ top: 100, bottom: 100 + height, left: 0, right: 300, width: 300, height, x: 0, y: 100 }) as DOMRect;

    return el;
}

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('how far one frame scrolls', () => {
    it('scrolls nothing in the middle of the pane, or outside it', () => {
        expect(edgeScrollStep(300, 100, 500)).toBe(0);
        expect(edgeScrollStep(99, 100, 500)).toBe(0);
        expect(edgeScrollStep(501, 100, 500)).toBe(0);
    });

    it('scrolls down in the bottom band and up in the top band, faster nearer the edge', () => {
        expect(edgeScrollStep(500, 100, 500)).toBe(AUTO_SCROLL_MAX_STEP);
        expect(edgeScrollStep(500 - AUTO_SCROLL_EDGE / 2, 100, 500)).toBe(AUTO_SCROLL_MAX_STEP / 2);
        expect(edgeScrollStep(100, 100, 500)).toBe(-AUTO_SCROLL_MAX_STEP);
        expect(edgeScrollStep(100 + AUTO_SCROLL_EDGE / 2, 100, 500)).toBe(-AUTO_SCROLL_MAX_STEP / 2);
        expect(edgeScrollStep(500 - AUTO_SCROLL_EDGE - 1, 100, 500)).toBe(0);
    });

    it('gives a short pane a quarter of its height as each band, so its middle never scrolls', () => {
        expect(edgeScrollStep(140, 100, 180)).toBe(0);
        expect(edgeScrollStep(179, 100, 180)).toBeGreaterThan(0);
        expect(edgeScrollStep(101, 100, 180)).toBeLessThan(0);
    });
});

describe('a drag held near the edge', () => {
    it('scrolls one step a frame while the pointer stays in the band, and says so after each step', () => {
        stubFrames();
        const el = pane();
        const onScroll = vi.fn();
        const auto = createEdgeAutoScroll({ getScroller: () => el, onScroll });

        auto.update(10, 495);
        expect(el.scrollTop).toBe(0);
        runFrame();
        const first = el.scrollTop;
        expect(first).toBeGreaterThan(0);
        runFrame();
        expect(el.scrollTop).toBeGreaterThan(first);
        expect(onScroll).toHaveBeenCalledTimes(2);
    });

    it('scrolls back up in the top band', () => {
        stubFrames();
        const el = pane();
        el.scrollTop = 200;
        const auto = createEdgeAutoScroll({ getScroller: () => el, onScroll: () => undefined });

        auto.update(10, 105);
        runFrame();
        expect(el.scrollTop).toBeLessThan(200);
    });

    it('stops when the pointer leaves the band, at the end of the pane, and when the drag ends', () => {
        stubFrames();
        const el = pane(400, 20);
        const onScroll = vi.fn();
        const auto = createEdgeAutoScroll({ getScroller: () => el, onScroll });

        auto.update(10, 495);
        runFrame();
        runFrame();
        expect(el.scrollTop).toBe(20);
        runFrame();
        // At its end the pane cannot move: no step is reported and no frame is left queued.
        expect(onScroll).toHaveBeenCalledTimes(2);
        expect(queued).toHaveLength(0);

        el.scrollTop = 0;
        auto.update(10, 300);
        runFrame();
        expect(el.scrollTop).toBe(0);

        auto.update(10, 495);
        auto.stop();
        runFrame();
        expect(el.scrollTop).toBe(0);
    });

    it('does not scroll for a pointer beside the pane', () => {
        stubFrames();
        const el = pane();
        const auto = createEdgeAutoScroll({ getScroller: () => el, onScroll: () => undefined });

        auto.update(400, 495);
        runFrame();
        expect(el.scrollTop).toBe(0);
    });
});
