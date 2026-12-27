<?php
declare(strict_types=1);

require_once __DIR__ . '/release-version.php';

/** Use published ancestors only. A failed workflow can leave an unpublished tag. */
function betaReleaseNotes(string $directory, string $repository, string $tag, array $published, ?array $existing = null): string
{
    $pattern = '/^v0\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)$/D';
    if (!preg_match($pattern, $tag)) throw new RuntimeException('Expected a v0.MINOR.PATCH beta tag.');
    $install = <<<MD
    Download `fileMagician.zip` to install or upgrade this beta. The accompanying `fileMagician.zip.sha256` verifies the download.

    See the [deployment guide]($repository/blob/$tag/DEPLOY.md) for hosting requirements, setup, and upgrades.
    MD;
    if ($existing !== null && (($existing['tagName'] ?? null) !== $tag || ($existing['isDraft'] ?? null) !== false
        || ($existing['author']['login'] ?? null) !== 'github-actions[bot]' || trim($existing['body'] ?? '') !== $install)) {
        throw new RuntimeException('Only published workflow releases with the original installation text can be updated.');
    }

    $tags = releaseGit(['tag', '--merged', "refs/tags/$tag", '--sort=-version:refname', '--list', 'v0.*'], $directory);
    if ($tags === null) throw new RuntimeException('Cannot read beta history. Check the tag and fetch full history.');
    $previous = null;
    foreach (explode("\n", $tags) as $candidate) {
        if (preg_match($pattern, $candidate) && version_compare(substr($candidate, 1), substr($tag, 1), '<')
            && in_array($candidate, $published, true)) {
            $previous = $candidate;
            break;
        }
    }

    $range = ($previous ? "refs/tags/$previous.." : '') . "refs/tags/$tag";
    $log = releaseGit(['log', '--no-merges', '--max-count=51', '--format=%H%x09%s', $range, '--'], $directory);
    if ($log === null) throw new RuntimeException('Cannot read the release commits.');
    $lines = $log === '' ? [] : explode("\n", $log);
    $notes = ["## What's Changed", ''];
    foreach (array_slice($lines, 0, 50) as $line) {
        [$sha, $subject] = array_pad(explode("\t", $line, 2), 2, '');
        // Commit messages are untrusted Markdown. Keep mentions and embedded links inert.
        $subject = preg_replace('/[[:cntrl:]]/', ' ', $subject);
        if (preg_match('/^(.{180})./us', $subject, $match)) $subject = $match[1] . '…';
        $subject = strtr(htmlspecialchars($subject, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'), [
            '@'=>'&#64;', '\\'=>'&#92;', '['=>'&#91;', ']'=>'&#93;', '`'=>'&#96;', '*'=>'&#42;', '_'=>'&#95;', '~'=>'&#126;',
        ]);
        $notes[] = '- ' . ($subject ?: 'Untitled commit') . ' ([' . substr($sha, 0, 7) . "]($repository/commit/$sha))";
    }
    if (!$lines) $notes[] = 'See the full changelog for this release.';
    if (count($lines) > 50) $notes[] = "\nShowing the 50 most recent changes.";
    $link = $previous ? "$repository/compare/$previous...$tag" : "$repository/commits/$tag";
    $label = $previous ? "$previous → $tag" : $tag;
    return implode("\n", $notes) . "\n\n**Full changelog** [$label]($link)\n\n## Installation\n\n$install\n";
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    $server = getenv('GITHUB_SERVER_URL') ?: 'https://github.com';
    $repo = getenv('GITHUB_REPOSITORY') ?: 'RN-Kushwaha/fileMagician';
    $published = file('php://stdin', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $existing = isset($argv[2]) ? json_decode(file_get_contents($argv[2]), true, flags: JSON_THROW_ON_ERROR) : null;
    if (isset($argv[2]) && !is_array($existing)) throw new RuntimeException('Cannot verify the published release.');
    echo betaReleaseNotes(dirname(__DIR__), "$server/$repo", $argv[1] ?? '', $published, $existing);
}
