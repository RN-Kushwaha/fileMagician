export const embedBlocks = {
    youtubeEmbed:{label:'YouTube video', fields:{heading:'Watch the video',embedUrl:''}},
    instagramEmbed:{label:'Instagram post or Reel', fields:{heading:'From Instagram',embedUrl:''}},
    xEmbed:{label:'X post', fields:{heading:'From X',embedUrl:''}},
};

export function readEmbed(type,value) {
    let url;
    try { url = new URL(value); } catch { return null; }
    if (url.protocol !== 'https:' || url.username || url.password || url.port) return null;
    const host = url.hostname.replace(/^(www|m|mobile)\./,'');
    const path = url.pathname.replace(/\/+$/,'');
    if (type === 'youtubeEmbed') {
        const id = host === 'youtu.be' ? path.slice(1)
            : host === 'youtube.com' && path === '/watch' ? url.searchParams.get('v')
            : ['youtube.com','youtube-nocookie.com'].includes(host) ? path.match(/^\/(?:embed|shorts|live)\/([^/]+)$/)?.[1] : '';
        if (!id || !/^[\w-]{11}$/.test(id)) return null;
        return {frame:'https://www.youtube-nocookie.com/embed/' + id, link:'https://www.youtube.com/watch?v=' + id};
    }
    if (type === 'instagramEmbed' && host === 'instagram.com') {
        const post = path.match(/^\/(p|reel|tv)\/([\w-]{1,64})(?:\/embed(?:\/captioned)?)?$/);
        if (!post) return null;
        const link = 'https://www.instagram.com/' + post[1] + '/' + post[2] + '/';
        return {frame:link + 'embed/',link};
    }
    if (type === 'xEmbed' && ['x.com','twitter.com'].includes(host)) {
        const post = path.match(/^\/([a-z0-9_]{1,15}|i\/web)\/status\/(\d{1,24})(?:\/(?:photo|video)\/\d+)?$/i);
        if (!post) return null;
        return {frame:'https://platform.twitter.com/embed/Tweet.html?dnt=true&id=' + post[2],
            link:'https://x.com/' + post[1] + '/status/' + post[2]};
    }
    return null;
}
