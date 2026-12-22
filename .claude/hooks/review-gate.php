<?php

/*
 * Keeps an agent from publishing commits that are not checked and reviewed. Claude Code runs it from .claude/settings.json
 * and Codex from .codex/hooks.json before a tool, with the call as JSON on the standard input.
 *
 * It runs with "php -n", which starts faster and has no extensions from php.ini: every shell command waits for it.
 *
 * A command that pushes, opens or merges a pull request, or deploys is refused until everything is committed, the checks
 * pass and the agent has been told to review the commits. Commits that come after that need a review of their own.
 *
 * shortcut: it cannot tell whether the agent did the review, does not follow a "cd" in the command to another worktree,
 * and does not see a push from a terminal. For those there is the CI.
 */

// Only at the start of a command: a text that mentions "git push" publishes nothing.
const PUBLISHES = <<<'REGEX'
~(?:^|[;&|({\n])\s*
(?:(?:
    \w+=(?:"[^"]*"|'[^']*'|\S*) | sudo|env|time|command|exec|nohup|then|do|else|php|(?:\S*/)?sail | timeout\s+\S+
    | (?:npx|bunx|pnpx|(?:pnpm|yarn)\s+dlx)(?:\s+-\S+)* | (?:bash|sh|zsh)(?:\s+-\w+)*
)\s+["']?)*
(?:[^\s;&|"']*/)?
(?:
    git (?:\s+(?:-[Cc]\s+(?:"[^"]*"|'[^']*'|\S+)|-\S+))* \s+push\b (?<push>[^;&|\n]*)
    | gh (?:\s+-\S+\s+\S+)* \s+(?:
        pr (?:\s+-\S+\s+\S+)* \s+(?:create|merge)\b
        | release\s+create\b | workflow\s+run\b | repo\s+create\b.*--push\b
        | api\b (?=.*(?:-X|--method)[\s=]*(?:PUT|POST|PATCH)) .*(?:merge|/refs|/contents|/releases|/dispatches)
    )
    | glab\s+mr\s+(?:create|merge)\b
    | (?:cloud|vapor|forge|fly|flyctl|netlify|railway|wrangler|dep|artisan) (?:@\S+)? (?:\s+pages)? \s+(?:deploy|ship)(?![\w:-])
    | (?:npm|pnpm|yarn|bun|composer) (?:\s+-\S+(?:\s+[^\s-]\S*)?)*? (?:\s+run)? \s+(?:deploy|ship|release)(?::(?!monitor|status|list|logs)[\w-]+)?(?![\w:-])
    | railway (?:@\S+)? \s+up\b
    | vercel (?:@\S+)? (?!\s+(?:dev|env|ls|list|logs|link|login|whoami|pull|build|inspect|help|--help|--version)\b) (?![\w.@-])
    | envoy\s+run\b
    | kubectl\s+apply\b
    | deploy\.sh\b
)~x
REGEX;

// What these leave in HEAD is not what the hook sees, because it looks before the command runs.
const MOVES_HEAD = '~\bgit\b[^;&|\n]*\s(?:am|checkout|cherry-pick|commit|merge|pull|rebase|reset|revert|switch)\b~';

const REVIEW = <<<'TEXT'
Not published yet. The automatic checks pass, but these changes need a review first:

    %s

Give the review to a fresh subagent if you can, with that command (it shows every commit, because all of them become public), what the user asked for and this list, but not your own conclusions. It must only read. Look for:
1. Vulnerabilities: missing authentication or authorization, access to the records of other users, unvalidated input, mass assignment, injection, XSS, secrets in the code, private data in the props of a page.
2. Regressions: callers, routes, pages, migrations or tests that relied on the previous behaviour, and data that could be lost.
3. Correctness: does it do what the user asked, also with empty, wrong or repeated input? Does a test cover the new behaviour?

Check each finding against the code, then fix the real ones. Do not weaken a check or a test to make it pass. If a serious risk is left, or a fix would change what the user asked for, ask the user before you publish.
Commit the fixes, then run the same command again. A secret in an earlier commit stays in the history: tell the user before you publish. When you answer, add for a person who does not program, in their language: what was checked, what you fixed, and any risk that is left.
TEXT;

$call = json_decode((string) stream_get_contents(STDIN), true) ?: [];
$command = '';
$pushes = [];
$isPush = false;

if (in_array($call['tool_name'] ?? '', ['Bash', 'PowerShell'], true)) {
    // Without the here-documents: they are text, such as the message of a commit.
    $command = preg_replace('~<<-?\s*(["\']?)(\w+)\1.*?\n\s*\2\b~s', '', (string) ($call['tool_input']['command'] ?? ''));

    if (! preg_match_all(PUBLISHES, (string) $command, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL)) {
        exit(0);
    }

    $pushes = array_filter(array_column($matches, 'push'), is_string(...));
    $isPush = count($pushes) === count($matches);
} elseif (preg_match('~__(get|list|search|read)[_-]~', (string) ($call['tool_name'] ?? ''))) {
    // The matcher lets through every tool of an MCP server whose name speaks of publishing.
    exit(0);
}

$root = dirname(__DIR__, 2);
$repository = git('rev-parse --path-format=absolute --git-common-dir');

if ($repository === null) {
    refuse('The review before publishing needs a git repository. Tell the user, and offer to run "git init" and commit.');
}

// The agent may have moved to a worktree of this project, or to another project, which is not the business of this hook.
if (is_dir($call['cwd'] ?? '')) {
    $project = $root;
    $root = $call['cwd'];

    if (git('rev-parse --path-format=absolute --git-common-dir') !== $repository) {
        exit(0);
    }

    $root = git('rev-parse --show-toplevel') ?? $project;
}

$head = git('rev-parse --verify HEAD');

if ($head === null || git('status --porcelain') !== '') {
    refuse('Not published: there are changes that are not committed, and only commits are checked. Commit what belongs to the work in a command of its own, then publish in another one. If you do not know whether a file belongs, ask the user. "git stash -u" puts the rest aside.');
}

if (preg_match(MOVES_HEAD, (string) $command)) {
    refuse('Not published: this command changes the branch before it publishes, so the checks would see the old commits. Run that part first, in a command of its own, then publish in another one.');
}

foreach ($pushes as $arguments) {
    $words = preg_split('/[\s"\')}]+/', $arguments, -1, PREG_SPLIT_NO_EMPTY);

    if (array_intersect($words, ['--delete', '-d']) !== []) {
        continue;
    }

    if (array_intersect($words, ['--all', '--branches', '--mirror']) !== []) {
        refuse('Not published: this pushes every branch, but the checks see only the current one. Push the branches one at a time.');
    }

    foreach ($words as $word) {
        $branch = explode(':', ltrim($word, '+'))[0];

        if ($branch !== git('branch --show-current') && git('rev-parse --verify '.escapeshellarg('refs/heads/'.$branch)) !== null) {
            refuse("Not published: this pushes the branch $branch, but the checks see only the current one. Run \"git switch\" to it first, in a command of its own.");
        }
    }
}

$file = git('rev-parse --absolute-git-dir').'/review-gate';
$reviewed = is_file($file) ? trim((string) file_get_contents($file)) : '';

if ($reviewed === $head) {
    exit(0);
}

$published = published();

if ($isPush && $published === $head) {
    exit(0);
}

// The tests empty the database of a cached configuration. The build comes before them, because they read its manifest.
$problems = run(['php artisan config:clear']) ?: run(['npm run build']) ?: run([
    'php artisan test',
    'php vendor/bin/pint --test',
    'php vendor/bin/phpstan analyse --no-progress',
    'npm run check',
    'npm run types:check',
]);

if ($problems !== []) {
    $reason = 'Not published: these checks fail. Fix the cause, not the check, commit, then run the same command again. "vendor/bin/pint" and "npm run check:fix" repair the formatting, "composer setup" installs what is missing. If you cannot fix it, tell the user in plain words, and do not look for another way to publish.';

    foreach ($problems as $command => $output) {
        $reason .= "\n\n$ $command\n$output";
    }

    refuse($reason);
}

file_put_contents($file, $head);

// What was reviewed before does not need it again, unless the remote has moved past it.
$base = isAncestor($reviewed, $head) && (! $isPush || $published === null || isAncestor($published, $reviewed)) ? $reviewed : $published;

// A deployment of what the remote already has, with no earlier review to start from: the checks are all there is.
if ($base === $head) {
    exit(0);
}

refuse(sprintf(REVIEW, 'git log -p --cc --reverse '.($base === null ? $head : "$base..$head")));

/** The last commit that the remote has too, as far as this clone knows. */
function published(): ?string
{
    foreach (['@{upstream}', 'origin/HEAD', 'origin/main', 'origin/master'] as $remote) {
        $commit = git('merge-base HEAD '.escapeshellarg($remote));

        if ($commit !== null) {
            return $commit;
        }
    }

    return null;
}

function isAncestor(string $commit, string $of): bool
{
    return $commit !== '' && git('merge-base --is-ancestor '.escapeshellarg($commit).' '.escapeshellarg($of)) !== null;
}

/** The output of a git command, or null when it fails. */
function git(string $arguments): ?string
{
    global $root;

    $process = proc_open("git $arguments", [1 => ['pipe', 'w'], 2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']], $pipes, $root);
    $output = stream_get_contents($pipes[1]);

    return proc_close($process) === 0 ? trim((string) $output) : null;
}

/**
 * Run the commands at the same time.
 *
 * @param  list<string>  $commands
 * @return array<string, string> The output of those that fail.
 */
function run(array $commands): array
{
    global $root;

    $running = [];

    foreach ($commands as $command) {
        $output = tmpfile();
        $running[$command] = [proc_open($command, [0 => ['pipe', 'r'], 1 => $output, 2 => $output], $pipes, $root), $output];
        fclose($pipes[0]);
    }

    $problems = [];

    foreach ($running as $command => [$process, $output]) {
        if (proc_close($process) !== 0) {
            rewind($output);
            $text = trim((string) stream_get_contents($output));
            // Codex moves a long reason to a file. The cause is at the start or at the end.
            $problems[$command] = strlen($text) > 1500 ? substr($text, 0, 700)."\n[...]\n".substr($text, -800) : $text;
        }
    }

    return $problems;
}

/** Refuse the call. The agent reads the reason. */
function refuse(string $reason): never
{
    echo json_encode(['hookSpecificOutput' => [
        'hookEventName' => 'PreToolUse',
        'permissionDecision' => 'deny',
        'permissionDecisionReason' => $reason,
    ]], JSON_INVALID_UTF8_SUBSTITUTE);

    exit(0);
}
