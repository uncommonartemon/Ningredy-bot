<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * A package with a published hole must not stand unseen (decision of 2026-12-30). GitHub asks both advisory lists on every
 * pull request and once a week without one; what is checked here is that nobody takes the asking away or makes it say yes.
 */
class KnownAdvisoriesTest extends TestCase
{
    public function test_github_asks_for_known_holes_in_both_lock_files_and_fails_on_the_grave_ones(): void
    {
        $workflow = $this->workflow();

        $this->assertMatchesRegularExpression('/^ *run: composer audit --locked\b.*$/m', $workflow);
        $this->assertMatchesRegularExpression('/^ *run: npm audit --omit=dev --audit-level=high$/m', $workflow);

        preg_match_all('/--ignore-severity[= ](\S+)/', $workflow, $let);
        $this->assertSame([], array_values(array_diff($let[1], ['low', 'medium'])), 'Only low and medium advisories are let through.');
        // A step that may fail quietly, or whose answer is thrown away, checks nothing.
        $this->assertDoesNotMatchRegularExpression('/continue-on-error|\|\||--no-dev|--ignore-unreachable|set \+e/', $workflow);
    }

    public function test_the_question_is_asked_on_a_pull_request_on_main_and_every_week_without_a_push(): void
    {
        $workflow = $this->workflow();

        $this->assertMatchesRegularExpression('/^  pull_request:$/m', $workflow);
        $this->assertMatchesRegularExpression('/^  push:\n    branches: \[main\]$/m', $workflow);
        // Five fields, the last one a day of the week.
        $this->assertMatchesRegularExpression("/^  schedule:\n(?: *#.*\n)*    - cron: '\d+ \d+ \* \* [0-6]'$/m", $workflow);
    }

    public function test_an_advisory_set_aside_for_an_update_stays_in_the_report_and_says_why(): void
    {
        $audit = json_decode((string) file_get_contents(base_path('composer.json')), true)['config']['audit'] ?? [];

        $this->assertNotFalse($audit['block-insecure'] ?? true, 'Composer itself refuses a version with a known hole.');
        $this->assertSame([], $audit['ignore-severity'] ?? []);
        foreach ($audit['ignore'] ?? [] as $id => $how) {
            $this->assertIsArray($how, "{$id}: a bare entry would silence the report too.");
            $this->assertSame('block', $how['apply'] ?? null, "{$id}: it may let the update through, never leave the report.");
            $this->assertGreaterThan(20, mb_strlen($how['reason'] ?? ''), "{$id}: the reason is missing.");
        }
    }

    /** The lines a runner reads, with the ends of lines of one system: Windows checks the file out with its own. */
    private function workflow(): string
    {
        $file = base_path('.github/workflows/advisories.yml');
        $this->assertFileExists($file);

        return (string) preg_replace('/\R/', "\n", (string) file_get_contents($file));
    }
}
