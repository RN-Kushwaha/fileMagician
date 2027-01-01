<?php
declare(strict_types=1);

/** Return a command's output, or null if Git is unavailable or the command fails. */
function releaseGit(array $arguments, string $directory, ?array $environment = null): ?string
{
    if (!function_exists('proc_open')) return null;
    $process = @proc_open(['git', ...$arguments], [0=>['pipe', 'r'], 1=>['pipe', 'w'], 2=>['pipe', 'w']], $pipes, $directory, $environment);
    if (!is_resource($process)) return null;
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return proc_close($process) === 0 && $output !== false && $error !== false ? trim($output) : null;
}

/** A local tag in HEAD's history rules out an upgrade, even with uncommitted edits. */
function releaseIncludesTag(string $directory, string $tag): bool
{
    if (!preg_match('/^v?\d+\.\d+\.\d+$/D', $tag) || !file_exists($directory . '/.git')) return false;
    // Ignore inherited repository overrides and prevent partial clones from fetching objects.
    return releaseGit(['--no-replace-objects', '--git-dir=' . $directory . '/.git',
        'merge-base', '--is-ancestor', 'refs/tags/' . $tag, 'HEAD'], $directory, [
            'PATH'=>getenv('PATH') ?: '/usr/bin:/bin', 'GIT_CONFIG_NOSYSTEM'=>'1', 'GIT_CONFIG_GLOBAL'=>'/dev/null',
            'GIT_NO_LAZY_FETCH'=>'1', 'GIT_ALLOW_PROTOCOL'=>'none',
        ]) === '';
}

/** Normalize a SemVer tag or return null for an invalid version. */
function normalizeReleaseVersion(string $tag): ?string
{
    if (!preg_match('/^v?(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(?:-([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?(?:\+([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?$/D', $tag, $matches)) return null;
    foreach (explode('.', $matches[4] ?? '') as $identifier) {
        if (strlen($identifier) > 1 && ctype_digit($identifier) && $identifier[0] === '0') return null;
    }
    return str_starts_with($tag, 'v') ? substr($tag, 1) : $tag;
}

/** A clean checkout at exactly one valid release version may use its tag. */
function releaseGitTag(string $directory): ?string
{
    $root = releaseGit(['rev-parse', '--show-toplevel'], $directory);
    if ($root === null || realpath($root) !== realpath($directory)) return null;
    $status = releaseGit(['status', '--porcelain', '--untracked-files=normal', '--ignore-submodules=none'], $directory);
    if ($status !== '') return null;
    // Git can hide modified files marked assume-unchanged or skip-worktree.
    $index = releaseGit(['ls-files', '-v'], $directory);
    if ($index === null || preg_match('/^(?:S|[a-z]) /m', $index)) return null;
    $tags = releaseGit(['tag', '--points-at', 'HEAD'], $directory);
    if ($tags === null || $tags === '') return null;
    $versions = [];
    foreach (preg_split('/\R/', $tags) as $tag) {
        $version = normalizeReleaseVersion($tag);
        if ($version !== null && (!isset($versions[$version]) || str_starts_with($tag, 'v'))) {
            $versions[$version] = $tag;
        }
    }
    return count($versions) === 1 ? reset($versions) : null;
}
