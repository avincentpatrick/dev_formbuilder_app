import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import Icon from './Icon.vue';
import { iconStrokeWidths, icons } from './icons';

/**
 * MdsIcon's stroke weight (M263, `R-56c2127b`).
 *
 * The set draws at 1.5, and a glyph made of zero-length strokes — `grip`'s six dots — is then only as wide as that
 * stroke: about 1px at `sm`. The weight is carried by the PATH, not by new geometry, so that a call site which strokes
 * its own svg at 3 (the builder's grips) computes the same value as before: a presentation attribute on the path beats
 * a `stroke-width` the path would otherwise inherit from its svg.
 */
describe('MdsIcon — the stroke each glyph is drawn with', () => {
    it('draws the grip at its own heavier stroke, on the path', () => {
        const w = mount(Icon, { props: { name: 'grip', size: 'sm' } });

        expect(w.find('path').attributes('d')).toBe(icons.grip);
        expect(w.find('path').attributes('stroke-width')).toBe('3');
    });

    it('leaves every other glyph to the set’s 1.5 on the svg', () => {
        const w = mount(Icon, { props: { name: 'copy' } });

        expect(w.attributes('stroke-width')).toBe('1.5');
        expect(w.find('path').attributes('stroke-width')).toBeUndefined();
    });

    it('names only glyphs that exist, each with a weight heavier than the set’s', () => {
        for (const [name, width] of Object.entries(iconStrokeWidths)) {
            expect(Object.keys(icons)).toContain(name);
            expect(width).toBeGreaterThan(1.5);
        }
    });
});
