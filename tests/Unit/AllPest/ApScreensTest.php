<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Static checks on the screens: they exist, sit behind the access check, and only call endpoints and scripts that exist. */
final class ApScreensTest extends TestCase
{
    private string $root;

    protected function setUp(): void { $this->root = dirname(__DIR__, 3); }

    /** @return string[] */
    private function pages(): array
    {
        return array_values(array_filter(glob($this->root . '/modules/allpest/*.php') ?: [], fn ($f) => basename($f) !== '_layout.php'));
    }

    public function testAllScreensExistAndStartWithTheAccessCheckedFrame(): void
    {
        $names = array_map('basename', $this->pages());
        foreach (['index.php', 'requests.php', 'treatment.php', 'signing.php', 'technicians.php', 'equipment.php', 'schedules.php', 'stock.php', 'settings.php'] as $n) {
            $this->assertContains($n, $names);
        }
        foreach ($this->pages() as $p) {
            $src = (string)file_get_contents($p);
            $this->assertStringContainsString('core/module_bootstrap.php', $src, basename($p));
            if (basename($p) !== 'allpest.php') { $this->assertStringContainsString('ap_page_start(', $src, basename($p)); }   // allpest.php is the sidebar launcher
        }
        $layout = (string)file_get_contents($this->root . '/modules/allpest/_layout.php');
        $this->assertStringContainsString("ApAccess::can(", $layout);
        $this->assertStringContainsString('http_response_code(403)', $layout);
        $this->assertStringContainsString('nu-csrf.js', $layout, 'state-changing calls must carry the CSRF token');
    }

    public function testEveryEndpointAndScriptAScreenUsesExists(): void
    {
        $files = array_merge($this->pages(), glob($this->root . '/assets/js/allpest/*.js') ?: []);
        foreach ($files as $f) {
            $src = (string)file_get_contents($f);
            preg_match_all("/(?:ApUi\.(?:get|post)|U\.(?:get|post))\(\s*'([a-z_]+\.php)'/", $src, $m);
            foreach ($m[1] as $api) { $this->assertTrue(is_file($this->root . '/api/allpest/' . $api), basename($f) . ' -> ' . $api); }
            preg_match_all('/allpest\/([a-z_]+\.js)/', $src, $js);
            foreach ($js[1] as $j) { $this->assertTrue(is_file($this->root . '/assets/js/allpest/' . $j), basename($f) . ' -> ' . $j); }
        }
    }

    public function testPhotosAreShrunkTo1600PixelsAtQuality075BeforeUpload(): void
    {
        $c = (string)file_get_contents($this->root . '/assets/js/allpest/compress.js');
        $this->assertStringContainsString('MAX = 1600', $c);
        $this->assertStringContainsString('QUALITY = 0.75', $c);
        $this->assertStringContainsString('1600', (string)file_get_contents($this->root . '/core/allpest/ApUploads.php'));
    }

    public function testPhotoUploadsShowProgressAndOfferFourSixEightOrTenToAPage(): void
    {
        $up = (string)file_get_contents($this->root . '/assets/js/allpest/upload.js');
        $this->assertStringContainsString('upload.onprogress', $up, 'bytes sent are reported while uploading');
        $this->assertStringContainsString('aria-valuenow', $up);
        foreach (['modules/allpest_jobs/allpest_jobs.php', 'modules/allpest_rof/allpest_rof.php'] as $f) {
            $src = (string)file_get_contents($this->root . '/' . $f);
            $this->assertStringContainsString('ApUpload.send', $src, $f . ' uploads with progress');
            $this->assertStringContainsString('per_page', $src, $f . ' sends the choice');
            $this->assertStringNotContainsString("fetch('api/allpest/upload.php'", $src, $f . ' no upload without progress');
        }
        $this->assertStringContainsString('[4, 6, 8, 10]', (string)file_get_contents($this->root . '/modules/allpest_jobs/allpest_jobs.php'));
        $this->assertStringContainsString('[4, 6, 8, 10]', (string)file_get_contents($this->root . '/modules/allpest_rof/allpest_rof.php'));
        $pub = (string)file_get_contents($this->root . '/public_allpest_request.php');
        $this->assertMatchesRegularExpression('#<script nonce="[^"]+" src="assets/js/allpest/upload\.js#', $pub, 'the strict CSP needs the nonce on the script');
        $this->assertStringContainsString('ApUpload.send', $pub);
        $settings = (string)file_get_contents($this->root . '/modules/allpest_settings/allpest_settings.php');
        $this->assertStringContainsString("'photos.per_page'", $settings);
        $api = (string)file_get_contents($this->root . '/api/allpest/settings.php');
        $this->assertStringContainsString("'photos.per_page'", $api);
        $this->assertStringContainsString("['4', '6', '8', '10']", $api, 'only the offered numbers are saved');
    }

    public function testPublicFormTakesPdfsButTheRecordOnlyPictures(): void
    {
        $pub = (string)file_get_contents($this->root . '/public_allpest_request.php');
        $this->assertMatchesRegularExpression('/id="photos"[^>]*accept="image\/\*,application\/pdf"/', $pub, 'customers may send PDFs');
        $rof = (string)file_get_contents($this->root . '/modules/allpest_rof/allpest_rof.php');
        $this->assertMatchesRegularExpression('/id="attfile"[^>]*accept="image\/\*"/', $rof);
        $this->assertStringNotContainsString('id="attfile" type="file" multiple accept="image/*,application/pdf"', $rof);
    }

    public function testTheViewerZoomsPdfsToo(): void
    {
        $v = (string)file_get_contents($this->root . '/assets/js/nu-doc-viewer.js');
        $this->assertStringContainsString('PDF_STEPS', $v, 'a ladder of zoom levels for PDFs');
        $this->assertMatchesRegularExpression('/function zoom\(f\)\s*\{\s*if \(!state\) return;\s*if \(state\.kind === .pdf.\)/', $v, 'the zoom buttons and + / - keys work on a PDF');
        $this->assertStringContainsString("'#toolbar=0&navpanes=0&zoom='", $v, 'zoom is passed to the PDF viewer');
        $this->assertStringContainsString("['zin', 'zout', 'zt'].forEach", $v, 'the buttons are shown for a PDF');
        $this->assertStringContainsString('nuv-zoomtxt', $v, 'the current level is shown');
    }

    public function testReadingSetsAreQueuedWithAClientUuidAndSentInOrder(): void
    {
        $q = (string)file_get_contents($this->root . '/assets/js/allpest/queue.js');
        $this->assertStringContainsString('client_uuid', $q);
        $this->assertStringContainsString('localStorage', $q);
        $this->assertStringContainsString("'online'", $q);
        $r = (string)file_get_contents($this->root . '/assets/js/allpest/rof.js');
        $this->assertStringContainsString('ApQueue.uuid()', $r);
        $this->assertStringContainsString('below the standard', $r);
    }

    public function testASignatureThatWasNotDrawnIsRefusedInTheBrowser(): void
    {
        $s = (string)file_get_contents($this->root . '/assets/js/allpest/signpad.js');
        $this->assertStringContainsString('return ink < 40 ? null', $s);
    }

    public function testJobsIsAListWithAnAddButtonAndAForm(): void
    {
        $j = (string)file_get_contents($this->root . '/modules/allpest_jobs/allpest_jobs.php');
        $this->assertStringContainsString('id="j-add"', $j, 'an Add button');
        $this->assertStringContainsString('<dialog id="j-dlg">', $j, 'the form opens in a dialog');
        $this->assertStringContainsString('showModal()', $j);
        $this->assertLessThan(strpos($j, '<dialog'), strpos($j, 'id="j-list"'), 'the list comes before the form');
        foreach (['requested', 'open', 'completed', 'cancelled'] as $st) { $this->assertStringContainsString("['$st'", $j, "filter for $st"); }
        foreach (["action: 'accept'", "action: 'decline'", "action: 'update'", "options=1"] as $needle) { $this->assertStringContainsString($needle, $j); }
    }

    public function testPublicServicePageIsLinkedBothWaysAndSendsToItsEndpoint(): void
    {
        $svc = (string)file_get_contents($this->root . '/public_allpest_service.php');
        $this->assertMatchesRegularExpression('#<script nonce="[^"]+" src="assets/js/allpest/upload\.js#', $svc);
        $this->assertStringContainsString("api/allpest/service_public.php", $svc);
        foreach (['spraying', 'misting', 'fogging'] as $x) { $this->assertStringContainsString('value="' . $x . '"', $svc); }
        $this->assertStringContainsString('public_allpest_request.php', $svc);
        $this->assertStringContainsString('public_allpest_service.php', (string)file_get_contents($this->root . '/public_allpest_request.php'));
        $this->assertStringNotContainsString('$_POST', $svc);
    }

    public function testBoardShowsFumigationRequestsOnly(): void
    {
        $b = (string)file_get_contents($this->root . '/modules/allpest_board/allpest_board.php');
        $l = (string)file_get_contents($this->root . '/core/allpest/ApRequestList.php');
        $this->assertStringContainsString("r.job_type = 'fumigation'", $l, 'the lists the board reads are fumigation only');
        $this->assertStringContainsString('?board=1', $b, 'and the board reads them from the server');
    }

    public function testInvoicesHaveBadgesFiltersPagingAndAModal(): void
    {
        $v = (string)file_get_contents($this->root . '/modules/allpest_invoices/allpest_invoices.php');
        $this->assertStringContainsString('<dialog id="inv">', $v, 'view and edit open in a modal');
        $this->assertStringContainsString('showModal()', $v);
        foreach (['ap-badge mail', 'ap-badge none', 'ap-badge err', "'notemailed'", "'emailed'", "'posted'", 'id="psize"', 'data-p=', 'data-open='] as $needle) { $this->assertStringContainsString($needle, $v, $needle); }
        $this->assertStringContainsString("'Edit' : 'View'", $v, 'Edit for a draft, View otherwise');
        $this->assertStringContainsString('LIMIT 1000', (string)file_get_contents($this->root . '/api/allpest/invoices.php'));
    }

    public function testRequestBoardIsACardBoardWithAModalAndBadges(): void
    {
        $b = (string)file_get_contents($this->root . '/modules/allpest_board/allpest_board.php');
        foreach (['<dialog id="reqpanel">', 'showModal()', 'class="bd-stats"', 'bd-card', 'id="bd-q"', 'bs-in_progress', 'max-width:720px', 'n_cont', 'rq-sec'] as $n) { $this->assertStringContainsString($n, $b, $n); }
        $this->assertStringNotContainsString('panel.hidden', $b, 'the panel is a modal now');
    }

    public function testServiceJobsHaveACertificateWithAPopupSignaturePad(): void
    {
        $j = (string)file_get_contents($this->root . '/modules/allpest_jobs/allpest_jobs.php');
        foreach (['<dialog id="c-dlg">', '<dialog id="s-dlg">', 'id="s-pad"', 'ApSignPad', 'data-cert=', 'api/allpest/job_cert.php', "action: 'sign'", 'stored signature', 'id="s-pad2"', 'tech_signature', 'o.officer_name'] as $n) { $this->assertStringContainsString($n, $j, $n); }
        $this->assertStringNotContainsString("j.has_tech_signature ? '' : ' disabled'", $j, 'the sign button is never disabled; the technician can draw once');
        $api = (string)file_get_contents($this->root . '/api/allpest/job_cert.php');
        foreach (['ApJobCert::sign', 'ApJobCert::save', 'ApJobCert::reopen', 'ApJobCert::pdf', 'ApAccess::'] as $n) { $this->assertStringContainsString($n, $api, $n); }
        $r = (string)file_get_contents($this->root . '/core/allpest/ApJobCertRenderer.php');
        $this->assertStringContainsString('ApBranding', $r, 'logo and details come from Settings');
        $this->assertStringContainsString('write2DBarcode', $r, 'a QR code for verification');
        $this->assertStringContainsString('ApJobCert::publicStatus', (string)file_get_contents($this->root . '/api/allpest/verify_public.php'));
        $this->assertStringNotContainsString("service === 'fogging'", $j, 'every service has a certificate');
        $this->assertStringContainsString("'jobcert.next'", (string)file_get_contents($this->root . '/api/allpest/settings.php'));
        $this->assertStringContainsString('jobcert.next', (string)file_get_contents($this->root . '/modules/allpest_settings/allpest_settings.php'));
    }

    public function testJobsCarryContainerNumbersAndVesselAndCompletedJobsCanBeEdited(): void
    {
        $j = (string)file_get_contents($this->root . '/modules/allpest_jobs/allpest_jobs.php');
        foreach (['id="j-vessel"', 'id="j-conts"', "r.status === 'completed'", 'container_nos'] as $needle) { $this->assertStringContainsString($needle, $j, $needle); }
        $p = (string)file_get_contents($this->root . '/public_allpest_service.php');
        $this->assertStringContainsString('name="container_nos"', $p);
        $this->assertStringContainsString('name="vessel"', $p);
    }

    public function testJobScreensCentreModalsShowInvoicesCountriesDurationsAndMixedContainers(): void
    {
        $css = (string)file_get_contents($this->root . '/assets/css/allpest-studio.css');
        $this->assertStringContainsString('dialog[open]{position:fixed;inset:0;margin:auto', $css, 'modals open in the middle');
        $j = (string)file_get_contents($this->root . '/modules/allpest_jobs/allpest_jobs.php');
        foreach (['value="mixed"', 'id="j-q20"', 'id="j-q40"', 'data-inv=', 'data-raise=', 'id="i-dlg"', 'api/allpest/invoices.php?id=', 'lookups_public.php', 'DURATIONS', 'autoClear'] as $needle) { $this->assertStringContainsString($needle, $j, $needle); }
        $this->assertStringContainsString("case 'raise_invoice'", (string)file_get_contents($this->root . '/api/allpest/jobs.php'));
    }

    public function testInvoicesShowAndFilterByTypeOfService(): void
    {
        $page = (string)file_get_contents($this->root . '/modules/allpest_invoices/allpest_invoices.php');
        foreach (['<th>Service</th>', 'id="svc"', 'r.job_type', 'fumigation', 'fogging', 'spraying', 'misting'] as $needle) { $this->assertStringContainsString($needle, $page, $needle); }
        $this->assertStringContainsString('r.job_type', (string)file_get_contents($this->root . '/api/allpest/invoices.php'), 'the list carries the service');
    }

    public function testInvoicesAndJobsFilterByDateAndThePublicFormsAreInTheNav(): void
    {
        $inv = (string)file_get_contents($this->root . '/modules/allpest_invoices/allpest_invoices.php');
        $job = (string)file_get_contents($this->root . '/modules/allpest_jobs/allpest_jobs.php');
        $this->assertStringContainsString('id="d-from"', $inv); $this->assertStringContainsString('id="d-to"', $inv); $this->assertStringContainsString('r.invoice_date', $inv);
        $this->assertStringContainsString('id="d-from"', $job); $this->assertStringContainsString('id="d-to"', $job); $this->assertStringContainsString('r.job_date', $job);
        require_once $this->root . '/core/allpest/ApForms.php';
        $this->assertArrayHasKey('allpest_public', ApForms::moduleEntries(), 'a sidebar entry for the public forms');
        $this->assertStringContainsString("'allpest_public'", (string)file_get_contents($this->root . '/assets/js/nubuilder-next.js'));
        $m = (string)file_get_contents($this->root . '/modules/allpest_public/allpest_public.php');
        foreach (['public_allpest_request.php', 'public_allpest_service.php', 'Copy link'] as $needle) { $this->assertStringContainsString($needle, $m, $needle); }
    }

    public function testTablesBecomeExpandableCardsOnSmallScreensAndFiltersStackThere(): void
    {
        $js = (string)file_get_contents($this->root . '/assets/js/allpest/cards.js');
        foreach (['data-label', 'aria-expanded', 'MutationObserver', 'dialog'] as $needle) { $this->assertStringContainsString($needle, $js, $needle); }
        $css = (string)file_get_contents($this->root . '/assets/css/allpest-studio.css');
        foreach (['.ap-cardrow', '.ap-cardrow.open', 'attr(data-label)', 'max-width:720px', ':has(table[data-cards="1"])'] as $needle) { $this->assertStringContainsString($needle, $css, $needle); }
        foreach (['allpest_jobs', 'allpest_invoices', 'allpest_certificates', 'allpest_records', 'allpest_gas'] as $m) {
            $this->assertStringContainsString('cards_include.php', (string)file_get_contents($this->root . "/modules/$m/$m.php"), $m);
        }
        foreach (['allpest_jobs' => 'jb', 'allpest_invoices' => 'iv'] as $m => $pre) {
            $src = (string)preg_replace('/\s+/', '', (string)file_get_contents($this->root . "/modules/$m/$m.php"));
            $this->assertStringContainsString("class=\"$pre-bar$pre-filters\"", str_replace('class="' . $pre . '-bar ' . $pre . '-filters"', 'class="' . $pre . '-bar' . $pre . '-filters"', $src), "$m has its own filter bar");
            $this->assertMatchesRegularExpression('/@media\(max-width:720px\)\{[^@]*\.' . $pre . '-filters\{[^}]*grid-template-columns:1fr1fr/', $src, "$m filters sit in two columns on phones");
            $this->assertStringNotContainsString('flex:1 1 220px;min-width:180px}@media', str_replace(' ', '', $src), 'a tall search box on phones');
        }
    }

    public function testAPlannedRofCanChangeItsEnclosureOrSplitAContainerOff(): void
    {
        $r = (string)file_get_contents($this->root . '/modules/allpest_rof/allpest_rof.php');
        foreach (['id="m_encbtn"', 'm_split', "action: 'enclosure'", "action: 'split'"] as $n) { $this->assertStringContainsString(str_replace('id="m_encbtn"', "m_encbtn", $n), $r, $n); }
        $this->assertStringContainsString('p.then(function () { editC(); })', $r, 'the editor reopens so the new enclosure asks for its length, width and height');
        $a = (string)file_get_contents($this->root . '/api/allpest/rof.php');
        $this->assertStringContainsString('ApRof::changeEnclosure', $a); $this->assertStringContainsString('ApRof::splitContainer', $a);
    }

    public function testTheEnclosureListIsAvailableToTheSectionCEditor(): void
    {
        $r = (string)file_get_contents($this->root . '/modules/allpest_rof/allpest_rof.php');
        $this->assertSame(1, preg_match_all('/\n  var encs = \{/', $r), 'declared once, at module level, so render() and editC() both see it');
        $this->assertSame(0, preg_match_all('/\n    var encs = \{/', $r));
    }
}
