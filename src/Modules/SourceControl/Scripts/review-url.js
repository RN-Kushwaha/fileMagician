import { reviewItemFromUrl, routeUrl } from '../../../Shared/Scripts/routes.js';

export function reviewFromUrl() {
    const query = new URLSearchParams(location.search);
    const path = reviewItemFromUrl();
    if (!path) return null;
    const checkpoint = query.get('checkpoint') || '';
    const from = query.get('from') || '', to = query.get('to') || '';
    if ((from || to) && (!from || !to || checkpoint)) return null;
    const line = query.get('line');
    return {path, checkpoint, from, to, line:/^\d{1,7}$/.test(line || '') ? Number(line) : 0};
}

export function reviewUrl(review) {
    const params = {review:review.path};
    if (review.checkpoint) params.checkpoint = review.checkpoint;
    if (review.from && review.to) { params.from = review.from; params.to = review.to; }
    if (review.line > 0) params.line = String(Math.floor(review.line));
    return routeUrl('manager', params);
}

export function sameReview(a, b) {
    return !!a && !!b && a.path === b.path && a.checkpoint === b.checkpoint && a.from === b.from && a.to === b.to;
}
