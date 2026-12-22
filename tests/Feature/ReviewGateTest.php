<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/** Runs the hook in a small project of its own, whose checks fail while a file named "broken" exists. */
class ReviewGateTest extends TestCase
{
    private string $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->project = sys_get_temp_dir().'/review-gate-'.uniqid();
        File::ensureDirectoryExists($this->project.'/.claude/hooks');
        File::copy(base_path('.claude/hooks/review-gate.php'), $this->project.'/.claude/hooks/review-gate.php');
        // Not the real ones, which take seconds.
        $this->write('npm', "#!/bin/sh\n");
        $this->write('php', "#!/bin/sh\n[ \"$1\" = artisan ] && [ -e broken ] && echo '1 test failed' && exit 1\nexit 0\n");
        File::chmod($this->project.'/npm', 0755);
        File::chmod($this->project.'/php', 0755);
        $this->write('.gitignore', '/ignored');
        Process::path($this->project)->run('git init')->throw();
        $this->commit('start.php');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->project);

        parent::tearDown();
    }

    public function test_it_ignores_commands_that_do_not_publish(): void
    {
        $commands = [
            'git status', 'git stash push', 'git --no-pager stash push', 'git commit -m "Document git push"', 'grep -rn "git push" .',
            'cat deploy.sh', 'git add deploy.sh', 'npm run build', 'gh pr view 1', 'gh api repos/a/b/pulls/1/merge', 'cloud deploy:monitor', 'vercel logs',
            "git commit -F - <<'EOF'\nDocument\ngit push\nEOF", "git commit -m \"\$(cat <<'EOF'\nDocument\ngit push\nEOF\n)\"",
            'grep -rn "npm run build\|git push" .', 'git commit -m "Refuse to publish (git push)"', "git commit -m 'Title\n\ngit push'",
            'echo a # (git push)', 'gh api repos/a/b/issues/3/comments -f body="Ready to merge"',
            // Each command counts on its own: together these look like a write to the releases.
            "gh api repos/a/b/issues; gh api -X GET search/issues -f q=x; gh api 'repos/a/b/releases?per_page=4'",
            'gh api -X GET repos/a/b/contents/c -f ref=main', "gh api graphql -f query='{ mergeable }'", "cat > run.sh <<'EOF'\ngit push\nEOF",
        ];

        foreach ($commands as $command) {
            $this->assertNull($this->refusal($command), $command);
        }

        $this->assertNull($this->refusal('', 'mcp__github__list_merge_requests'));
    }

    public function test_it_stops_every_way_to_publish(): void
    {
        // Without git it refuses at once, so this does not run the checks for each command.
        File::deleteDirectory($this->project.'/.git');

        $commands = [
            'git push', 'git push -u origin main', 'git -C "/a b" push', 'git add -A && git commit -m x && git push --force', '(cd x; git push)',
            'gh pr create --fill', 'gh -R a/b pr merge 1', 'gh pr -R a/b merge 1', 'gh api -X PUT repos/a/b/pulls/1/merge', 'glab mr merge 1',
            'cloud deploy', 'php artisan deploy', 'npm run deploy', 'npm --prefix . run deploy', 'railway up', 'npx vercel', 'vercel --prod',
            'npx wrangler pages deploy', './deploy.sh', 'bash scripts/deploy.sh',
            'npx -y vercel --prod', 'npx wrangler@latest deploy', 'timeout 60 git push', 'GIT_SSH_COMMAND="ssh -i k" git push', 'bash -c "git push"',
            "cat <<EOF && git push\nx\nEOF", "bash <<'EOF'\ngit push\nEOF", "git commit -m \"\$(cat <<'EOF'\nx\nEOF\n)\" && git push origin \"main\"",
            'bash -lc "cd . && git push"', 'bash -c "true" && git push origin "main"', 'if ! git push; then true; fi', 'until git push; do true; done', 'eval "git push"',
            "git \\\n push", 'sudo -E git push', 'gh api repos/a/b/releases -f tag_name=v1', 'cloud -n deploy',
            "gh api graphql -f query='mutation { mergePullRequest }'",
            "# Let's push\ngit push && echo 'done'", "git commit -m 'it'\\''s done' && git push origin 'main'", 'out="$(git push 2>&1)"; echo "$out"',
            'gh api repos/a/b/issues; gh api repos/a/b/releases -f tag_name=v1',
            'gh api repos/a/b/pulls/1/merge --jq ".sha | .[0:7]" -X PUT', 'gh api "repos/a/b/releases?x=1&y=2" -f tag_name=v1',
            'gh api -X PUT -f commit_message="Fix a; add b" repos/a/b/pulls/1/merge', "gh api graphql -f query='mutation {\n  mergePullRequest\n}'",
            'gh repo create a/b --description "Orders & invoices" --source=. --push',
            'gh api -X PUT repos/a/b/pulls/1/merge && gh api -X GET repos/a/b',
            'gh pr comment 1 --body "'.str_repeat("a; b | c\n", 20000).'" && git push', "cat <<'EOF' && git push\n".str_repeat("a; b | c\n", 20000).'EOF',
            'if true; then git push; fi', '{ git push; }', 'vendor/bin/sail npm run deploy', 'npm run deploy:staging',
        ];

        foreach ($commands as $command) {
            $this->assertStringContainsString('needs a git repository', (string) $this->refusal($command), $command);
        }

        $this->assertStringContainsString('needs a git repository', (string) $this->refusal('', 'mcp__github__push_files'));
    }

    public function test_an_mcp_tool_cannot_send_files_past_the_checks(): void
    {
        $this->addRemote();
        $this->git('remote add github https://github.com/a/b.git');

        $this->assertStringContainsString('nobody checked', (string) $this->refusal('', 'mcp__github__push_files', input: ['owner' => 'a', 'repo' => 'b']));
        $this->assertNull($this->refusal('', 'mcp__github__push_files', input: ['owner' => 'a', 'repo' => 'notes']));
    }

    public function test_a_pull_request_is_checked_out_and_reviewed_before_it_is_merged(): void
    {
        $this->addRemote();
        $this->assertNull($this->refusal('git push'));
        $main = trim($this->git('branch --show-current'));
        $this->git('switch -c feature');
        $this->commit('feature.php');
        $this->git('push -u origin feature HEAD:refs/pull/7/head');
        $this->git("switch $main");

        $this->assertStringContainsString('the pull request 7', (string) $this->refusal('gh pr merge 7 --squash'));
        $this->assertStringContainsString('the pull request 7', (string) $this->refusal('gh api -X PUT repos/a/b/pulls/7/merge'));
        $this->assertStringContainsString('the pull request 7', (string) $this->refusal('', 'mcp__github__merge_pull_request', input: ['pullNumber' => 7]));

        $this->assertStringContainsString('this merges feature', (string) $this->refusal('gh pr merge feature --squash'));
        $this->assertStringContainsString('the pull request 7', (string) $this->refusal('gh pr merge --squash --body "Adds 3 tests; more" 7'));
        $this->assertNull($this->refusal('gh pr create --title "Fix the merge of 7 carts"'));
        $this->assertNull($this->refusal("gh pr merge --squash --body \"Changes:\n\n- 7 tests\n- update feature\""));

        $this->git('switch feature');
        $this->assertStringContainsString('feature.php', $this->toReview($this->refusal('gh pr merge 7 --squash')));
        $this->assertNull($this->refusal('gh pr merge 7 --squash'));
    }

    public function test_commits_are_reviewed_once_before_they_are_published(): void
    {
        $this->assertStringContainsString('start.php', $this->toReview($this->refusal('git push')));
        $this->assertNull($this->refusal('git push'));
    }

    public function test_changes_must_be_committed_first(): void
    {
        $this->refusal('git push');
        $this->write('fix.php', '');

        $this->assertStringContainsString('not committed', (string) $this->refusal('git push'));
    }

    public function test_a_commit_after_the_review_needs_a_review_of_its_own(): void
    {
        $this->refusal('git push');
        $this->commit('fix.php');

        $review = $this->toReview($this->refusal('git push'));
        $this->assertStringContainsString('fix.php', $review);
        $this->assertStringNotContainsString('start.php', $review);
        $this->assertNull($this->refusal('git push'));
    }

    public function test_failing_checks_never_pass(): void
    {
        $this->commit('broken');

        foreach (range(1, 2) as $attempt) {
            $this->assertStringContainsString('1 test failed', (string) $this->refusal('git push'));
        }
    }

    public function test_only_what_the_remote_does_not_have_is_reviewed(): void
    {
        $this->addRemote();
        $this->assertNull($this->refusal('git push'));

        // A file that comes and goes stays in the history.
        $this->commit('secret.php');
        $this->git('rm secret.php');
        $this->git('commit -m Remove');

        $review = $this->toReview($this->refusal('git push'));
        $this->assertStringContainsString('secret.php', $review);
        $this->assertStringNotContainsString('start.php', $review);
    }

    public function test_a_deployment_checks_what_was_pushed_without_a_review(): void
    {
        $this->addRemote();
        $this->assertNull($this->refusal('cloud deploy'));

        $this->commit('pushed.php');
        $this->git('push');
        $this->assertStringContainsString('pushed.php', $this->toReview($this->refusal('cloud deploy')));

        $this->commit('broken');
        $this->git('push');
        $this->assertStringContainsString('1 test failed', (string) $this->refusal('git push && cloud deploy'));
        $this->assertStringContainsString('1 test failed', (string) $this->refusal('cloud deploy'));
    }

    public function test_another_branch_must_be_checked_out_first(): void
    {
        $this->git('branch other');

        $this->assertStringContainsString('this pushes other', (string) $this->refusal('git push origin other'));
        $this->assertStringContainsString('this pushes other', (string) $this->refusal('git push origin other:main'));
        $this->assertStringContainsString('this pushes other', (string) $this->refusal("git push origin 'other'"));
        $this->assertStringContainsString('more than the current branch', (string) $this->refusal('git push --all'));
        $this->assertStringContainsString('changes the branch', (string) $this->refusal('git merge other && git push'));
        $this->toReview($this->refusal('git push -u origin reset-password'));
    }

    public function test_commits_outside_the_current_branch_are_not_published(): void
    {
        $this->addRemote();
        $this->git('tag old');
        $this->git('switch -c other');
        $this->commit('other.php');
        $this->git('tag new');
        $this->git('switch -');

        foreach (['refs/heads/other', trim($this->git('rev-parse other')).':refs/heads/x', 'new'] as $source) {
            $this->assertStringContainsString('only the current branch', (string) $this->refusal("git push origin $source"), $source);
        }

        $this->assertStringContainsString('more than the current branch', (string) $this->refusal('git push --tags'));
        $this->assertStringContainsString('more than the current branch', (string) $this->refusal("git push origin 'refs/heads/*'"));
        $this->assertNull($this->refusal('git push origin old'));
    }

    public function test_a_branch_that_follows_a_local_one_is_not_published(): void
    {
        $this->addRemote();
        $this->commit('local.php');
        $this->git('switch -c feature --track '.trim($this->git('branch --show-current')));

        $this->assertStringContainsString('local.php', $this->toReview($this->refusal('git push origin feature')));
    }

    public function test_deleting_a_remote_branch_needs_no_review(): void
    {
        $this->write('draft.php', '');

        $this->assertNull($this->refusal('git push origin --delete old'));
    }

    public function test_it_follows_the_agent_to_a_worktree_but_not_to_another_project(): void
    {
        $this->refusal('git push');
        $this->git('worktree add ignored/tree -b tree');
        File::put($this->project.'/ignored/tree/new.php', '');

        $this->assertStringContainsString('not committed', (string) $this->refusal('git push', cwd: $this->project.'/ignored/tree'));
        $this->assertNull($this->refusal('git push'));

        Process::path($this->project)->run('git init ignored/other')->throw();
        $this->assertNull($this->refusal('git push', cwd: $this->project.'/ignored/other'));
    }

    private function write(string $path, string $content): void
    {
        File::put($this->project.'/'.$path, $content);
    }

    private function commit(string $path): void
    {
        $this->write($path, '');
        $this->git('add -A');
        $this->git("commit -m $path");
    }

    private function addRemote(): void
    {
        $this->git('init --bare ignored/remote.git');
        $this->git('remote add origin ./ignored/remote.git');
        $this->git('push -u origin HEAD');
    }

    private function git(string $arguments): string
    {
        return Process::path($this->project)->run("git -c user.name=Test -c user.email=test@example.com $arguments")->throw()->output();
    }

    /** Runs the command that the message tells the agent to run. */
    private function toReview(?string $reason): string
    {
        $this->assertSame(1, preg_match('/git (log -p .+)/', (string) $reason, $match), (string) $reason);

        return $this->git($match[1]);
    }

    /**
     * The reason why the hook refuses the call, or null when it lets it through.
     *
     * @param  array<string, mixed>  $input
     */
    private function refusal(string $command, string $tool = 'Bash', ?string $cwd = null, array $input = []): ?string
    {
        $output = Process::path($this->project)
            ->env(['PATH' => $this->project.PATH_SEPARATOR.getenv('PATH')])
            ->input((string) json_encode(['tool_name' => $tool, 'tool_input' => ['command' => $command, ...$input], 'cwd' => $cwd ?? $this->project]))
            ->run([PHP_BINARY, '-n', '.claude/hooks/review-gate.php'])
            ->throw()
            ->output();

        return $output === '' ? null : json_decode($output, true, flags: JSON_THROW_ON_ERROR)['hookSpecificOutput']['permissionDecisionReason'];
    }
}
