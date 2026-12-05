// Scrolling a pane while something is dragged near its edge (M263, `R-480b2be5`).
//
// A drag reads the place under the pointer, and a pane that scrolls on its own (`.builder-preview`) has places below and
// above what is on screen. Without this, a question could reach them only by scrolling with the wheel mid-drag, or by
// keyboard. While the pointer sits in a band along the top or bottom edge, the pane scrolls — faster the deeper the
// pointer is in the band — once per animation frame, and after each step the drag is told so, to read the place under
// the pointer again: the pointer has not moved, but what is under it has.
//
// Written for any pointer drag over a scrolling pane, not for the Preview's alone: Structure's drag (`useCanvasReorder.ts`)
// has the same gap and is filed to adopt it.

/** How tall the edge band is, in CSS pixels, at most; a short pane gets a quarter of its height. */
export const AUTO_SCROLL_EDGE = 48;
/** The furthest a pane scrolls in one frame, at the very edge. About 960px a second at 60 frames. */
export const AUTO_SCROLL_MAX_STEP = 16;

export interface EdgeAutoScrollHost {
    /** The element that scrolls, or null when there is none on screen. */
    getScroller: () => HTMLElement | null;
    /** The pane has just scrolled: read the place under the pointer again. */
    onScroll: () => void;
}

export interface EdgeAutoScroll {
    /** The pointer is here (client coordinates): scroll while it is in a band, stop when it leaves. */
    update: (x: number, y: number) => void;
    /** The drag is over, dropped or cancelled. */
    stop: () => void;
}

/**
 * How far to scroll for a pointer at `y` over a box from `top` to `bottom`: negative up, positive down, zero outside both
 * bands (and outside the box — a pointer that has left the pane is not asking it to scroll).
 */
export function edgeScrollStep(y: number, top: number, bottom: number): number {
    if (y < top || y > bottom) return 0;
    const band = Math.min(AUTO_SCROLL_EDGE, (bottom - top) / 4);
    if (band <= 0) return 0;
    if (y < top + band) return -Math.ceil(((top + band - y) / band) * AUTO_SCROLL_MAX_STEP);
    if (y > bottom - band) return Math.ceil(((y - (bottom - band)) / band) * AUTO_SCROLL_MAX_STEP);

    return 0;
}

export function createEdgeAutoScroll(host: EdgeAutoScrollHost): EdgeAutoScroll {
    let frame: number | null = null;
    let lastX = 0;
    let lastY = 0;

    function tick(): void {
        frame = null;
        const scroller = host.getScroller();
        if (scroller === null) return;

        const rect = scroller.getBoundingClientRect();
        const inside = lastX >= rect.left && lastX <= rect.right;
        const step = inside ? edgeScrollStep(lastY, rect.top, rect.bottom) : 0;
        if (step === 0) return;

        const before = scroller.scrollTop;
        scroller.scrollTop = before + step;
        // At the end of the pane there is nothing left to bring on screen, and no reason to keep a frame queued.
        if (scroller.scrollTop === before) return;

        host.onScroll();
        frame = requestAnimationFrame(tick);
    }

    return {
        update(x: number, y: number): void {
            lastX = x;
            lastY = y;
            if (frame === null) frame = requestAnimationFrame(tick);
        },
        stop(): void {
            if (frame !== null) cancelAnimationFrame(frame);
            frame = null;
        },
    };
}
