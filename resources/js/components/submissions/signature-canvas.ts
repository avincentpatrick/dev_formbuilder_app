/**
 * M187 (`R-af2d278b`) — the drawing behind {@link SignaturePad.vue}, kept apart from the component so the rules can be
 * read and tested without a canvas (happy-dom draws nothing).
 *
 * A point is stored as a fraction of the pad's width and height, so a pad that changes size — a phone turned on its
 * side — redraws the same signature at the new size instead of losing it, and the saved picture is drawn from the same
 * strokes at a fixed size whatever the screen was.
 *
 * M264 (`R-82eda4dc`) — and a TYPED signature: the person's name, set in a handwriting face on the same guide line and
 * saved as the same 900 × 300 picture, for anyone who cannot draw one (a keyboard, a screen reader, a shaking hand).
 * The face is Caveat (SIL Open Font License 1.1, `fonts/OFL.txt`), its Latin subset only — every letter of Latin-1,
 * ñ included — bundled INTO this module's chunk rather than fetched:
 *  - the pad loads lazily, so only a form with a Signature question pays its ~49 KB, and a guest who opened the form
 *    online can still type a signature offline, because the bytes came with the code;
 *  - the face is built from those bytes ({@link FontFace} over a buffer), which fetches nothing — so no page's
 *    Content-Security-Policy needs a `font-src` for it, and none sets one today.
 * `docs/ux/exceptions-log.md` records why a second typeface is allowed at all.
 */
import signatureFontDataUrl from './fonts/caveat-latin.woff2?inline';

export interface PadPoint {
    x: number;
    y: number;
}

export type PadStroke = PadPoint[];

/** How long the pen stays up before the drawing is saved: long enough for the next stroke of the same signature. */
export const SETTLE_MS = 800;

/** The saved picture, in pixels: 3:1 like the pad, on white, so it prints and embeds in the PDF as it was drawn. */
export const EXPORT_WIDTH = 900;
export const EXPORT_HEIGHT = 300;

/** The pad's height is a third of its width, so a vertical fraction counts a third as much as a horizontal one. */
const ASPECT = EXPORT_HEIGHT / EXPORT_WIDTH;

/** Below this much ink (in pad widths) the strokes are a tap or a dot, not a signature. */
const MIN_INK = 0.02;

const INK = '#111111';
const PAPER = '#ffffff';

function clamp(value: number): number {
    return Math.min(1, Math.max(0, value));
}

/** Where a pointer is, as a fraction of the pad; a stroke that runs off the pad stays on its edge. */
export function toPadPoint(clientX: number, clientY: number, rect: { left: number; top: number; width: number; height: number }): PadPoint {
    const width = rect.width > 0 ? rect.width : 1;
    const height = rect.height > 0 ? rect.height : 1;

    return { x: clamp((clientX - rect.left) / width), y: clamp((clientY - rect.top) / height) };
}

/** The length of every stroke together, in pad widths. */
export function inkLength(strokes: readonly PadStroke[]): number {
    let length = 0;
    for (const stroke of strokes) {
        for (let i = 1; i < stroke.length; i += 1) {
            length += Math.hypot(stroke[i].x - stroke[i - 1].x, (stroke[i].y - stroke[i - 1].y) * ASPECT);
        }
    }

    return length;
}

/** Whether the strokes amount to a signature at all — a tap or a dot does not, and is never saved. */
export function hasInk(strokes: readonly PadStroke[]): boolean {
    return inkLength(strokes) >= MIN_INK;
}

/** Paint the strokes on white, filling a canvas of `width` × `height` device pixels. */
export function drawStrokes(ctx: CanvasRenderingContext2D, strokes: readonly PadStroke[], width: number, height: number): void {
    ctx.fillStyle = PAPER;
    ctx.fillRect(0, 0, width, height);
    ctx.strokeStyle = INK;
    ctx.fillStyle = INK;
    ctx.lineWidth = Math.max(1.5, width / 300);
    ctx.lineCap = 'round';
    ctx.lineJoin = 'round';

    for (const stroke of strokes) {
        if (stroke.length === 0) {
            continue;
        }
        if (stroke.length === 1) {
            ctx.beginPath();
            ctx.arc(stroke[0].x * width, stroke[0].y * height, ctx.lineWidth / 2, 0, Math.PI * 2);
            ctx.fill();
            continue;
        }
        ctx.beginPath();
        ctx.moveTo(stroke[0].x * width, stroke[0].y * height);
        for (let i = 1; i < stroke.length; i += 1) {
            ctx.lineTo(stroke[i].x * width, stroke[i].y * height);
        }
        ctx.stroke();
    }
}

/** The saved picture: the strokes redrawn at {@link EXPORT_WIDTH} × {@link EXPORT_HEIGHT} on white, as a PNG. */
export function exportPng(strokes: readonly PadStroke[]): Promise<Blob> {
    return renderPng((ctx) => drawStrokes(ctx, strokes, EXPORT_WIDTH, EXPORT_HEIGHT));
}

function renderPng(paint: (ctx: CanvasRenderingContext2D) => void): Promise<Blob> {
    return new Promise((resolve, reject) => {
        const canvas = document.createElement('canvas');
        canvas.width = EXPORT_WIDTH;
        canvas.height = EXPORT_HEIGHT;
        const ctx = canvas.getContext('2d');
        if (ctx === null) {
            reject(new Error('This browser cannot save a drawing.'));
            return;
        }
        paint(ctx);
        canvas.toBlob((blob) => (blob === null ? reject(new Error('The signature could not be saved.')) : resolve(blob)), 'image/png');
    });
}

// ── A typed signature (M264) ─────────────────────────────────────────────────────────────────────────

/** The family the bundled face is registered under — our own name, so it never collides with an installed Caveat. */
export const SIGNATURE_FONT_FAMILY = 'Meridian Signature';

/** Where the name sits, matching the pad's guide line (`.signature__line`: 6% in from each side, 25% up from the foot). */
const TYPED_INSET = 0.06;
const TYPED_BASELINE = 0.75;

/** The name's size as a share of the pad's height, before it is shrunk to fit a long name on the line. */
const TYPED_SIZE = 0.42;

let fontReady: Promise<boolean> | null = null;

/** The bundled face's bytes, from the data URL Vite inlined — decoded here so loading it is never a request. */
function fontBytes(dataUrl: string): Uint8Array<ArrayBuffer> {
    const binary = atob(dataUrl.slice(dataUrl.indexOf(',') + 1));
    const bytes = new Uint8Array(binary.length);
    for (let i = 0; i < binary.length; i += 1) {
        bytes[i] = binary.charCodeAt(i);
    }

    return bytes;
}

/**
 * Register the handwriting face once, and say whether it can be used. A browser without the FontFace API — or a face
 * that will not load — answers false, and the name is set in the browser's own cursive instead: still the person's name,
 * still a picture, never a failed save.
 */
export function loadSignatureFont(): Promise<boolean> {
    if (fontReady !== null) {
        return fontReady;
    }
    fontReady = (async (): Promise<boolean> => {
        if (typeof FontFace === 'undefined' || typeof document === 'undefined' || !('fonts' in document)) {
            return false;
        }
        try {
            const face = new FontFace(SIGNATURE_FONT_FAMILY, fontBytes(signatureFontDataUrl));
            await face.load();
            document.fonts.add(face);

            return true;
        } catch {
            return false;
        }
    })();

    return fontReady;
}

function typedFont(sizePx: number): string {
    return `${sizePx}px "${SIGNATURE_FONT_FAMILY}", cursive`;
}

/**
 * Set a typed name on white, filling a canvas of `width` × `height` device pixels, on the guide line and shrunk to fit
 * between its ends. Returns the size it was set at — 0 for an empty name, which leaves the paper blank.
 */
export function drawTypedName(ctx: CanvasRenderingContext2D, name: string, width: number, height: number): number {
    ctx.fillStyle = PAPER;
    ctx.fillRect(0, 0, width, height);

    const text = name.trim();
    if (text === '') {
        return 0;
    }

    const room = width * (1 - 2 * TYPED_INSET);
    let size = Math.round(height * TYPED_SIZE);
    ctx.font = typedFont(size);
    const measured = ctx.measureText(text).width;
    if (measured > room) {
        size = Math.max(1, Math.floor((size * room) / measured));
        ctx.font = typedFont(size);
    }

    ctx.fillStyle = INK;
    ctx.textAlign = 'left';
    ctx.textBaseline = 'alphabetic';
    ctx.fillText(text, width * TYPED_INSET, height * TYPED_BASELINE);

    return size;
}

/** The saved picture of a typed name, at the drawn signature's size — set only once the face is ready (or known absent). */
export async function exportTypedPng(name: string): Promise<Blob> {
    await loadSignatureFont();

    return renderPng((ctx) => drawTypedName(ctx, name, EXPORT_WIDTH, EXPORT_HEIGHT));
}
