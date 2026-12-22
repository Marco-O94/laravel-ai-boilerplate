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
 * takes what one remote has as published on all of them, and does not see a push from a terminal. For those there is the CI.
 */

// Only at the start of a command and not in quotes: a text that mentions "git push" publishes nothing.
const PUBLISHES = <<<'REGEX'
~(?:\\.|(?<!\S)\#[^\n]*|"(?:[^"\\]++|\\.)*+"|'[^']*')(*SKIP)(*F) | (?:^|[;&|({`\n])\s*
(?:(?:
    \w+=(?:"[^"]*"|'[^']*'|\S*) | (?:sudo|env)(?:\s+-\S+)* | !|if|elif|while|until|eval|time|command|exec|nohup|then|do|else|php|(?:\S*/)?sail | timeout\s+\S+
    | (?:npx|bunx|pnpx|(?:pnpm|yarn)\s+dlx)(?:\s+-\S+)* | (?:bash|sh|zsh)(?:\s+-\w+)*
)\s+["']?)*
(?:[^\s;&|"']*/)?
(?:
    git (?:\s+(?:-[Cc]\s+(?:"[^"]*"|'[^']*'|\S+)|-\S+))* \s+push\b (?<push>[^;&|\n]*)
    | gh (?:\s+-\S+\s+\S+)* \s+(?:
        pr (?:\s+-\S+\s+\S+)* \s+(?:create|merge)\b
        | release\s+create\b | workflow\s+run\b | repo\s+create\b[^;&|\n]*--push\b
        | api\b (?![^;&|\n]*(?:-X|--method)[\s=]*GET) (?![^;&|\n]*\bgraphql\b(?![^;&|\n]*\bmutation\b))
            (?=[^;&|\n]*(?:(?:-X|--method)[\s=]*(?:PUT|POST|PATCH)|\s-[fF]|\s--(?:raw-)?field\b|\s--input\b)) [^;&|\n]*(?:/merges?\b|mergePullRequest|AutoMerge|/refs|/contents|/releases|/dispatches)
    )
    | glab\s+mr\s+(?:create|merge)\b
    | (?:cloud|vapor|forge|fly|flyctl|netlify|railway|wrangler|dep|artisan) (?:@\S+)? (?:\s+-\S+)* (?:\s+pages)? \s+(?:deploy|ship)(?![\w:-])
    | (?:npm|pnpm|yarn|bun|composer) (?:\s+-\S+(?:\s+[^\s-]\S*)?)*? (?:\s+run)? \s+(?:deploy|ship|release)(?::(?!monitor|status|list|logs)[\w-]+)?(?![\w:-])
    | railway (?:@\S+)? \s+up\b
    | vercel (?:@\S+)? (?!\s+(?:dev|env|ls|list|logs|link|login|whoami|pull|build|inspect|help|--help|--version)\b) (?![\w.@-])
    | envoy\s+run\b
    | kubectl\s+apply\b
    | deploy\.sh\b
)~x
REGEX;

// What these leave in HEAD is not what the hook sees, because it looks before the command runs.
const MOVES_HEAD = '~\bgit(?:\s+(?:-[Cc]\s+(?:"[^"]*"|\'[^\']*\'|\S+)|-\S+))*\s+(?:am|checkout|cherry-pick|commit|merge|pull|rebase|reset|revert|switch)(?![\w-])~';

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
$tool = (string) ($call['tool_name'] ?? '');
$input = $call['tool_input'] ?? [];

if (in_array($tool, ['Bash', 'PowerShell'], true)) {
    $command = (string) ($input['command'] ?? '');
    $command = preg_replace([
        '~\\\\\n~',
        // The here-documents are text, such as the message of a commit, unless a shell reads them.
        '~(?<![\w.-])(?:ba|z)?sh(?!\S)[^\n;&|]*<<(*SKIP)(*F)|<<-?\s*(["\']?)(\w+)\1([^\n]*)(?:\n.*?)??\n\s*\2\b~s',
        // What a shell gets in quotes are commands.
        '~((?<![\w.-])(?:(?:ba|z)?sh\b[^\n;&|"\']*\s-\w*c|eval)\s+)(["\'])(.*?)(?<!\\\\)\2~s',
        // A command in quotes still runs: "$(git push)".
        '~"\$\(([^"()]*)\)"~',
    ], [' ', '$3', "$1\n$3\n", '$($1)'], $command) ?? $command;
    // A separator in quotes does not end a command. PUBLISHES cannot tell: with quotes in its loops, long commands exceed the limits of PCRE.
    $command = preg_replace_callback(
        '~\\\\.|(?<!\S)#[^\n]*|"(?:[^"\\\\]++|\\\\.)*+"|\'[^\']*\'~s',
        fn (array $match): string => $match[0][0] === '#' ? $match[0] : strtr($match[0], ";&|\n", '    '),
        $command,
    ) ?? $command;

    if (! preg_match_all(PUBLISHES, $command, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL)) {
        exit(0);
    }

    $pushes = array_filter(array_column($matches, 'push'), is_string(...));
    $pushes = array_map(fn (string $push): array => preg_split('/[\s"\')}]+/', $push, -1, PREG_SPLIT_NO_EMPTY) ?: [], $pushes);
    $isPush = count($pushes) === count($matches);
} elseif (preg_match('~__(get|list|search|read)[_-]~', $tool)) {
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

// The tool of an MCP server can work on another repository.
if (isset($input['owner'], $input['repo']) && stripos((string) git('remote -v'), $input['owner'].'/'.$input['repo']) === false) {
    exit(0);
}

if (preg_match('~push_files|create_or_update_file~', $tool)) {
    refuse('Not published: this tool sends files that nobody checked. Commit them here, then use "git push".');
}

$updates = array_filter($pushes, fn (array $words): bool => array_intersect($words, ['--delete', '-d']) === []);

if ($isPush && $updates === []) {
    exit(0);
}

$head = git('rev-parse --verify HEAD');

if ($head === null || git('status --porcelain') !== '') {
    refuse('Not published: there are changes that are not committed, and only commits are checked. Commit what belongs to the work in a command of its own, then publish in another one. If you do not know whether a file belongs, ask the user. "git stash -u" puts the rest aside.');
}

if (preg_match(MOVES_HEAD, $command)) {
    refuse('Not published: this command changes the branch before it publishes, so the checks would see the old commits. Run that part first, in a command of its own, then publish in another one.');
}

$remotes = explode("\n", (string) git('remote'));

foreach ($updates as $words) {
    if (preg_grep('~^--(?:all|branches|mirror)$|\*~', $words) || (in_array('--tags', $words, true) && git('tag --no-merged HEAD') !== '')) {
        refuse('Not published: this pushes more than the current branch, which is all that the checks see. Name what to push, one branch or tag at a time.');
    }

    foreach (array_diff($words, $remotes) as $word) {
        $source = explode(':', ltrim($word, '+'))[0];
        $commit = $source === '' || $source[0] === '-' ? null : git('rev-parse --verify '.escapeshellarg($source.'^{commit}'));

        if ($commit === null || $source === git('branch --show-current')) {
            continue;
        }

        if (! isAncestor($commit, (string) $head) || git('rev-parse --verify '.escapeshellarg('refs/heads/'.$source)) !== null) {
            refuse("Not published: this pushes $source, but the checks see only the current branch. Run \"git switch\" to its branch first, in a command of its own.");
        }
    }
}

// The text of a merge can hold numbers and names that are not what it merges.
$command = preg_replace('~\s(?:-[bt]|--(?:body|subject|message|squash-message))[\s=]*(?:"(?:[^"\\\\]++|\\\\.)*+"|\'[^\']*\')~s', ' ', $command) ?? $command;
$isMerge = preg_match('~\b[pm]r(?:\s+-\S+\s+\S+)*\s+merge\b|/merge\b~', $command) || str_contains($tool, 'merge');
$pull = $input['pullNumber'] ?? $input['pull_number'] ?? $input['merge_request_iid'] ?? null;

if ($pull === null && preg_match('~\b[pm]r(?:\s+-\S+\s+\S+)*\s+merge\b[^;&|\n]*?[\s/](\d+)(?![\w-])|/pulls/(\d+)/merge\b~', $command, $match)) {
    $pull = end($match);
}

if ($pull === null && preg_match('~\b[pm]r(?:\s+-\S+\s+\S+)*\s+merge\b([^;&|\n]*)~', $command, $match)) {
    foreach (preg_split('/[\s"\']+/', $match[1], -1, PREG_SPLIT_NO_EMPTY) as $word) {
        if (! in_array(git('rev-parse --verify '.escapeshellarg('refs/remotes/origin/'.$word)), [null, $head], true)) {
            refuse("Not published: this merges $word, but the checks see only the current commit. Run \"git switch $word\" and \"git pull\" first, in a command of their own.");
        }
    }
}

if ($isMerge && $pull !== null) {
    $commit = strtok((string) git(sprintf('ls-remote origin refs/pull/%1$d/head refs/merge-requests/%1$d/head', $pull)), "\t");

    if ($commit !== false && $commit !== $head) {
        refuse("Not published: this merges the pull request $pull, but the checks see only the current commit. Run \"gh pr checkout $pull\" (\"glab mr checkout $pull\" on GitLab) first, in a command of its own.");
    }
}

$file = git('rev-parse --absolute-git-dir').'/review-gate';
$reviewed = is_file($file) ? trim((string) file_get_contents($file)) : '';

if ($reviewed === $head) {
    exit(0);
}

// The upstream of a pull request is its own branch. What counts is what the main branch does not have yet.
$published = published($isMerge);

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
function published(bool $isMerge): ?string
{
    // A branch can also follow a local one, which is not published.
    $upstream = $isMerge ? '' : (string) git('rev-parse --symbolic-full-name '.escapeshellarg('@{upstream}'));

    foreach ([str_starts_with($upstream, 'refs/remotes/') ? $upstream : '', 'origin/HEAD', 'origin/main', 'origin/master'] as $remote) {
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
