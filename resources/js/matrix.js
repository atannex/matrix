/**
 * atannex/matrix browser client. No dependencies.
 *
 *   import { Matrix } from './vendor/matrix.js';
 *
 *   const post = new Matrix(token);             // token: $post->matrixToken()
 *   post.trackView();                           // once the item is on screen
 *   post.trackReading();                        // engaged reading time
 *   await post.react('like');                   // → { stats, reactions, state }
 *   await post.rate(5);
 *   await post.comment('Great read!', { replyTo: 12 });
 *
 *   Matrix.autoTrack();                         // every [data-matrix-token]: tracks,
 *                                               // loads all their state in one request
 *                                               // and keeps copies of an item in step
 *
 * Every write resolves to the item's fresh totals and the visitor's state.
 * Errors reject with { status, message, errors, reason }; reason says why a
 * 403 was refused: 'sign_in', 'verify_email', 'closed', 'unsupported' or
 * 'forbidden'.
 */

const BASE = (document.querySelector('meta[name="matrix-base"]')?.content || '/matrix').replace(/\/$/, '');

function csrf() {
    return document.querySelector('meta[name="csrf-token"]')?.content || '';
}

function headers() {
    return {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-CSRF-TOKEN': csrf(),
        'X-Requested-With': 'XMLHttpRequest',
    };
}

function beacon(path, data) {
    const body = new FormData();
    Object.entries(data).forEach(([key, value]) => value !== undefined && value !== null && body.append(key, value));
    body.append('_token', csrf());

    if (navigator.sendBeacon && navigator.sendBeacon(`${BASE}/beacon/${path}`, body)) {
        return;
    }

    fetch(`${BASE}/beacon/${path}`, { method: 'POST', body, credentials: 'same-origin', keepalive: true }).catch(() => {});
}

// When the visitor last scrolled, moved, typed or touched; one set of
// listeners for every item being read.
let lastActivity = Date.now();

function watchActivity() {
    if (watchActivity.started) {
        return;
    }

    watchActivity.started = true;
    ['scroll', 'mousemove', 'keydown', 'touchstart'].forEach((e) => addEventListener(e, () => { lastActivity = Date.now(); }, { passive: true }));
}

// Whenever an item changes, every element showing it re-renders: a like in a
// feed card also lights up the same story's button in the sidebar.
function syncCopies() {
    if (syncCopies.started) {
        return;
    }

    syncCopies.started = true;
    document.addEventListener('matrix:updated', ({ detail }) => {
        if (detail.stats) {
            document.querySelectorAll('[data-matrix-token]').forEach((element) => {
                element.dataset.matrixToken === detail.token && Matrix.render(element, detail);
            });
        }
    });
}

// What data-matrix-action may call.
const ACTIONS = new Set([
    'react', 'unreact', 'like', 'dislike', 'rate', 'unrate', 'unreview', 'share',
    'bookmark', 'unbookmark', 'follow', 'unfollow', 'report', 'likeComment', 'deleteComment',
]);

export class Matrix {
    constructor(token) {
        if (!token) {
            throw new Error('Matrix needs the item\'s tracking token.');
        }

        this.token = token;
        this.viewed = false;
        this.stopReading = null;
    }

    /* ------------------------------------------------------------------ */
    /* Tracking                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * Record a view once the element is at least half visible for a second.
     */
    trackView(element = null) {
        if (this.viewed) {
            return;
        }

        const send = () => {
            if (!this.viewed) {
                this.viewed = true;
                beacon('view', { token: this.token });
            }
        };

        if (!element || !('IntersectionObserver' in window)) {
            send();
            return;
        }

        let timer = null;
        const observer = new IntersectionObserver(([entry]) => {
            if (entry.isIntersecting) {
                timer = setTimeout(() => { send(); observer.disconnect(); }, 1000);
            } else {
                clearTimeout(timer);
            }
        }, { threshold: 0.5 });

        observer.observe(element);
    }

    /**
     * Count seconds while the tab is visible, the element (when given) is on
     * screen and the reader was active in the last 30 s; report every 15 s and
     * when the page is hidden. Returns a function that reports what is left
     * and stops tracking (call it when the item leaves the page, e.g. on
     * client-side navigation).
     */
    trackReading({ element = null, idleAfter = 30, every = 15 } = {}) {
        if (this.stopReading) {
            return this.stopReading;
        }

        let seconds = 0;
        let first = true;
        let onScreen = true;
        let observer = null;

        watchActivity();

        if (element && 'IntersectionObserver' in window) {
            onScreen = false;
            observer = new IntersectionObserver(([entry]) => { onScreen = entry.isIntersecting; });
            observer.observe(element);
        }

        const flush = () => {
            if (seconds > 0) {
                beacon('read', { token: this.token, seconds, first: first ? 1 : 0 });
                seconds = 0;
                first = false;
            }
        };

        const timer = setInterval(() => {
            if (onScreen && document.visibilityState === 'visible' && Date.now() - lastActivity < idleAfter * 1000) {
                seconds++;
            }

            if (seconds >= every) {
                flush();
            }
        }, 1000);

        const hidden = () => document.visibilityState === 'hidden' && flush();
        addEventListener('visibilitychange', hidden);
        addEventListener('pagehide', flush);

        this.stopReading = () => {
            flush();
            clearInterval(timer);
            observer?.disconnect();
            removeEventListener('visibilitychange', hidden);
            removeEventListener('pagehide', flush);
            this.stopReading = null;
        };

        return this.stopReading;
    }

    trackClick({ placement = null, page = location.pathname } = {}) {
        // The beacon's own Referer is this page; where the visitor came from is document.referrer.
        let referrer = null;
        try { referrer = document.referrer ? new URL(document.referrer).hostname : null; } catch { /* not a URL */ }

        beacon('click', { token: this.token, placement, page, referrer });
    }

    /* ------------------------------------------------------------------ */
    /* API                                                                 */
    /* ------------------------------------------------------------------ */

    async request(method, path = '', data = null) {
        const response = await fetch(`${BASE}/${this.token}${path}`, {
            method,
            credentials: 'same-origin',
            headers: headers(),
            body: data && method !== 'GET' ? JSON.stringify(data) : undefined,
        });

        const json = response.status === 204 ? {} : await response.json().catch(() => ({}));

        if (!response.ok) {
            throw { status: response.status, message: json.message || response.statusText, errors: json.errors || {}, reason: json.reason || null };
        }

        this.dispatch(json);

        return json;
    }

    dispatch(detail) {
        document.dispatchEvent(new CustomEvent('matrix:updated', { detail: { token: this.token, ...detail } }));
    }

    state() { return this.request('GET'); }

    react(type, { toggle = true } = {}) { return this.request('POST', '/reactions', { type, toggle }); }
    unreact() { return this.request('DELETE', '/reactions'); }
    like() { return this.react('like'); }
    dislike() { return this.react('dislike'); }

    rate(value, { dimension = 'overall', comment = null } = {}) { return this.request('POST', '/ratings', { value, dimension, comment }); }
    unrate(dimension = 'overall') { return this.request('DELETE', '/ratings', { dimension }); }

    reviews({ perPage = 10, sort = 'helpful' } = {}) { return this.request('GET', `/reviews?${new URLSearchParams({ per_page: perPage, sort })}`); }
    review(body, { rating = null, title = null, guestName = null, guestEmail = null } = {}) {
        return this.request('POST', '/reviews', { body, rating, title, guest_name: guestName, guest_email: guestEmail });
    }
    unreview() { return this.request('DELETE', '/reviews'); }

    comments({ limit = 20, offset = 0 } = {}) { return this.request('GET', `/comments?${new URLSearchParams({ limit, offset })}`); }
    comment(body, { replyTo = null, guestName = null, guestEmail = null } = {}) {
        return this.request('POST', '/comments', { body, reply_to: replyTo, guest_name: guestName, guest_email: guestEmail });
    }
    editComment(id, body) { return this.request('PATCH', `/comments/${id}`, { body }); }
    deleteComment(id) { return this.request('DELETE', `/comments/${id}`); }
    likeComment(id) { return this.request('POST', `/comments/${id}/like`); }

    share(platform) { return this.request('POST', '/shares', { platform }); }

    bookmark(collection = 'default', note = null) { return this.request('POST', '/bookmark', { collection, note }); }
    unbookmark(collection = null) { return this.request('DELETE', '/bookmark', { collection }); }

    follow(notify = true) { return this.request('POST', '/follow', { notify }); }
    unfollow() { return this.request('DELETE', '/follow'); }

    report(reason, details = null) { return this.request('POST', '/reports', { reason, details }); }

    /* ------------------------------------------------------------------ */
    /* Declarative                                                         */
    /* ------------------------------------------------------------------ */

    /**
     * Totals and state for many items (elements with data-matrix-token) in
     * one request per hundred, rendered into each element. Resolves to
     * { token: { stats, reactions, state } }; unknown or closed items are
     * left out.
     */
    static async load(elements) {
        const byToken = new Map();

        elements.forEach((element) => {
            const token = element.dataset.matrixToken;
            byToken.set(token, [...(byToken.get(token) || []), element]);
        });

        const tokens = [...byToken.keys()];
        const data = {};

        for (let i = 0; i < tokens.length; i += 100) {
            const response = await fetch(`${BASE}/batch`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: headers(),
                body: JSON.stringify({ tokens: tokens.slice(i, i + 100) }),
            });

            if (!response.ok) {
                throw { status: response.status, message: response.statusText, errors: {}, reason: null };
            }

            Object.assign(data, (await response.json()).data || {});
        }

        Object.entries(data).forEach(([token, detail]) => byToken.get(token)?.forEach((element) => Matrix.render(element, detail)));

        return data;
    }

    /**
     * <article data-matrix-token="…" data-matrix-track="view read">
     *   <button data-matrix-action="like">👍 <span data-matrix-stat="reactions.like"></span></button>
     *   <button data-matrix-action="share" data-matrix-arg="whatsapp">Share</button>
     * </article>
     */
    static autoTrack(root = document, { load = true } = {}) {
        const bound = [];

        syncCopies();

        root.querySelectorAll('[data-matrix-token]').forEach((element) => {
            // Calling autoTrack again (after rendering more items) leaves bound elements alone.
            if (element.matrix) {
                return;
            }

            bound.push(element);

            const matrix = new Matrix(element.dataset.matrixToken);
            element.matrix = matrix;
            const track = (element.dataset.matrixTrack || 'view').split(/\s+/);

            track.includes('view') && matrix.trackView(element);
            track.includes('read') && matrix.trackReading({ element });

            element.addEventListener('click', async (event) => {
                const button = event.target.closest('[data-matrix-action]');

                // A button inside a nested item (a comment in an article) is that item's.
                if (!button || button.closest('[data-matrix-token]') !== element || !ACTIONS.has(button.dataset.matrixAction)) {
                    return;
                }

                event.preventDefault();

                // disabled does nothing on <a> or <span>.
                if (button.dataset.busy) {
                    return;
                }

                button.dataset.busy = '1';
                button.disabled = true;

                try {
                    // The answer renders through matrix:updated (syncCopies), here and in every copy.
                    await matrix[button.dataset.matrixAction](...(button.dataset.matrixArg ? [button.dataset.matrixArg] : []));
                } catch (error) {
                    element.dispatchEvent(new CustomEvent('matrix:error', { detail: error, bubbles: true }));
                } finally {
                    delete button.dataset.busy;
                    button.disabled = false;
                }
            });
        });

        // Fresh totals and the visitor's own state, also on pages served from a cache.
        if (load && bound.length) {
            Matrix.load(bound).catch((error) => document.dispatchEvent(new CustomEvent('matrix:error', { detail: error })));
        }

        return bound;
    }

    static render(element, { stats = {}, state = {} } = {}) {
        element.querySelectorAll('[data-matrix-stat]').forEach((node) => {
            const value = stats[node.dataset.matrixStat];
            node.textContent = typeof value === 'number' ? value.toLocaleString() : '0';
        });

        element.querySelectorAll('[data-matrix-action="like"], [data-matrix-action="dislike"], [data-matrix-action="react"]').forEach((node) => {
            const type = node.dataset.matrixArg || node.dataset.matrixAction;
            node.setAttribute('aria-pressed', String(state.reaction === type));
        });
    }
}

export default Matrix;
