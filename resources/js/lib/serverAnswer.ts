/**
 * What an answer to the ticket queue means. Only the app itself can end the session (a redirect to the PIN
 * screen, 401, 403). A server restart or deploy answers 502/503 from the proxy as an HTML page: that is the
 * server being away for a moment, and the page must keep asking, not stop printing until someone signs in.
 */
export function queueAnswer(res: { redirected: boolean; status: number; contentType: string | null }): 'ok' | 'down' | 'signed-out' {
    if (res.redirected || res.status === 401 || res.status === 403) return 'signed-out';
    if (res.status < 200 || res.status >= 300) return 'down';

    return res.contentType?.includes('json') ? 'ok' : 'signed-out';
}
