/**
 * Defer creating the media player until the user activates the preview. This
 * keeps a folder of media files from making playback requests on open.
 */
import { createElement, Play } from 'lucide';

export function mediaPreview(tag, url, name, compact = false) {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = compact ? 'quiet mediaPreviewTrigger compact' : 'mediaPreviewTrigger';
    button.title = 'Play preview of ' + name;
    button.setAttribute('aria-label', button.title);
    button.append(createElement(Play, {'aria-hidden': 'true'}));
    if (!compact) button.append('Play preview');

    button.onclick = () => {
        const player = document.createElement(tag);
        player.controls = true;
        player.preload = 'none';
        player.title = name;
        player.setAttribute('aria-label', name);
        if (tag === 'video') player.playsInline = true;
        player.src = url;
        button.replaceWith(player);
        player.focus({preventScroll: true});
        player.play().catch(() => { /* Native controls remain available. */ });
    };
    return button;
}
