import { describe, expect, it } from 'vitest';
import { queueAnswer } from '../../resources/js/lib/serverAnswer';

const json = 'application/json';
const html = 'text/html; charset=utf-8';

describe('queueAnswer', () => {
    it('reads the ticket queue', () => {
        expect(queueAnswer({ redirected: false, status: 200, contentType: json })).toBe('ok');
    });

    it('keeps asking while the server restarts during a deploy', () => {
        expect(queueAnswer({ redirected: false, status: 502, contentType: html })).toBe('down');
        expect(queueAnswer({ redirected: false, status: 503, contentType: html })).toBe('down');
        expect(queueAnswer({ redirected: false, status: 500, contentType: json })).toBe('down');
        expect(queueAnswer({ redirected: false, status: 419, contentType: json })).toBe('down');
    });

    it('stops only when the app ends the session', () => {
        expect(queueAnswer({ redirected: true, status: 200, contentType: html })).toBe('signed-out');
        expect(queueAnswer({ redirected: false, status: 401, contentType: json })).toBe('signed-out');
        expect(queueAnswer({ redirected: false, status: 403, contentType: html })).toBe('signed-out');
        expect(queueAnswer({ redirected: false, status: 200, contentType: html })).toBe('signed-out');
    });
});
