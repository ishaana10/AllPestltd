<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApOfficers'] as $c) { require_once dirname(__DIR__, 3) . "/core/allpest/$c.php"; }

/** The Supervising officers screen replaces the plain table form, in the same style as Treatment schedules. */
final class ApOfficersScreenTest extends TestCase
{
    private ApTestDb $db;
    private function src(string $rel): string { return (string)file_get_contents(dirname(__DIR__, 3) . '/' . $rel); }

    protected function setUp(): void
    {
        $this->db = new ApTestDb();
        ApSchema::ensure($this->db);
        ApDb::set($this->db);
    }

    public function testSaveCreatesAndUpdates(): void
    {
        $id = ApOfficers::save(['full_name' => ' Ana Ravu ', 'designation' => 'Senior Officer', 'email' => 'ana@baf.test']);
        $row = $this->db->fetchOne('SELECT * FROM ap_officers WHERE id = ?', [$id]);
        $this->assertSame('Ana Ravu', $row['full_name']);
        $this->assertSame('active', $row['status']);
        ApOfficers::save(['id' => $id, 'full_name' => 'Ana Ravu', 'designation' => 'Chief', 'email' => '', 'status' => 'inactive']);
        $row = $this->db->fetchOne('SELECT * FROM ap_officers WHERE id = ?', [$id]);
        $this->assertSame('Chief', $row['designation']);
        $this->assertSame('inactive', $row['status']);
        $this->assertTrue($row['email'] === null || $row['email'] === '');
    }

    public function testBadInputIsRefused(): void
    {
        foreach ([['full_name' => ''], ['full_name' => 'A', 'email' => 'nope'], ['full_name' => 'A', 'status' => 'gone']] as $in) {
            try { ApOfficers::save($in); $this->fail2($in); } catch (InvalidArgumentException $e) { $this->assertNotSame('', $e->getMessage()); }
        }
    }

    private function fail2(array $in): void { $this->assertTrue(false, 'should refuse ' . json_encode($in)); }

    public function testViewCountsActiveAndMissingEmail(): void
    {
        ApOfficers::save(['full_name' => 'A One', 'email' => 'a@x.test']);
        ApOfficers::save(['full_name' => 'B Two']);
        ApOfficers::save(['full_name' => 'C Three', 'status' => 'inactive', 'email' => 'c@x.test']);
        $v = ApOfficers::view();
        $this->assertSame(3, $v['counts']['total']);
        $this->assertSame(2, $v['counts']['active']);
        $this->assertSame(1, $v['counts']['no_email']);
        $this->assertCount(3, $v['items']);
    }

    public function testScreenAndWiring(): void
    {
        $m = $this->src('modules/allpest_officers/allpest_officers.php');
        foreach (['admin.officers', 'id="tiles"', 'id="of-chips"', 'id="of-list"', 'id="q"', 'api/allpest/officers.php', 'ApModal.open', 'data-act="edit"', 'data-act="toggle"', 'id="n_go"', 'What is a supervising officer?', 'role="status"'] as $n) {
            $this->assertTrue(str_contains($m, $n), "screen has $n");
        }
        $f = $this->src('core/allpest/ApForms.php');
        $this->assertTrue(str_contains($f, "'allpest_officers' =>"));
        $this->assertTrue(str_contains($f, "'ap_officers' => 'allpest_officers'"));
        $js = $this->src('assets/js/nubuilder-next.js');
        $this->assertTrue(str_contains($js, "ap_officers: 'allpest_officers'"));
        $this->assertTrue(str_contains($js, "'allpest_officers'"));
    }
}
