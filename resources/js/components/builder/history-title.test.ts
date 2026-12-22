/**
 * M271 (`R-7b52d58b`, `D241` A) — Undo and Redo say on hover what a press would reverse.
 */
import { describe, expect, it } from 'vitest';
import { historyTitle } from './history-title';

describe('the hover title of Undo and Redo', () => {
    it('names what a press would reverse, after the visible word', () => {
        expect(historyTitle('Undo', 'Edit Age')).toBe('Undo: Edit Age');
        expect(historyTitle('Redo', 'Delete Age and 1 rule that compared with it')).toBe('Redo: Delete Age and 1 rule that compared with it');
    });

    it('is the bare word when there is nothing to reverse, or nothing to name', () => {
        expect(historyTitle('Undo', null)).toBe('Undo');
        expect(historyTitle('Redo', null)).toBe('Redo');
        expect(historyTitle('Undo', '  ')).toBe('Undo');
    });
});
