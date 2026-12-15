<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Fumigation requests and pest control jobs show the same progress strip as invoices, so staff always see where a job is. */
final class ApProgressStepsTest extends TestCase
{
    private function src(string $p): string { return (string)file_get_contents(dirname(__DIR__, 3) . '/' . $p); }

    public function testSharedStripStyleExistsAndHidesOtherLabelsOnPhones(): void
    {
        $c = $this->src('assets/css/allpest-studio.css');
        foreach (['.ap-steps', '.ap-steps li.now', '.ap-steps li.done'] as $n) { $this->assertTrue(str_contains($c, $n), "css has $n"); }
        $this->assertTrue(str_contains($c, '.ap-steps li:not(.now) .stl'), 'only the current step keeps its label on a phone');
    }

    public function testRequestPanelShowsTheFumigationStages(): void
    {
        $b = $this->src('modules/allpest_board/allpest_board.php');
        foreach (['ap-steps', 'Received', 'Confirmed', 'Scheduled', 'In progress', 'Completed', 'Invoiced', 'invoice_status'] as $n) { $this->assertTrue(str_contains($b, $n), "board panel has $n"); }
        $api = $this->src('api/allpest/requests.php');
        $this->assertTrue(str_contains($api, "'invoice_status'"), 'the request API says whether it is invoiced');
    }

    public function testJobDialogShowsThePestControlStages(): void
    {
        $j = $this->src('modules/allpest_jobs/allpest_jobs.php');
        foreach (['id="j-steps"', 'ap-steps', 'Requested', 'Accepted', 'Work done', 'Invoiced', 'invoice_status'] as $n) { $this->assertTrue(str_contains($j, $n), "jobs dialog has $n"); }
    }

    public function testRecordOfFumigationShowsTheTreatmentStages(): void
    {
        $r = $this->src('modules/allpest_rof/allpest_rof.php');
        foreach (['ap-steps noprint', 'Pre-check', 'Gas applied', 'Exposure', 'Ventilation', 'Closed', 'Signed', 'd.locked'] as $n) { $this->assertTrue(str_contains($r, $n), "record of fumigation has $n"); }
    }
}
