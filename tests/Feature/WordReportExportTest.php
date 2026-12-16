<?php

namespace Tests\Feature;

use App\Models\{Dpcr, Ipcr, Office, OfficeTarget, PerformanceTarget, ReportGeneration, TargetDocument, Upcr, User};
use App\Services\WordReport;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WordReportExportTest extends TestCase
{
    use RefreshDatabase;

    private function documentXml(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'word-report-');
        unlink($path);
        $path .= '.zip';
        try {
            file_put_contents($path, $bytes);
            $zip = new \PharData($path);
            $this->assertTrue(isset($zip['[Content_Types].xml']));
            $this->assertTrue(isset($zip['_rels/.rels']));
            $this->assertTrue(isset($zip['word/styles.xml']));
            $xml = $zip['word/document.xml']->getContent();
            $dom = new \DOMDocument;
            $this->assertTrue($dom->loadXML($xml));
            unset($zip);
            return $xml;
        } finally {
            if (is_file($path)) unlink($path);
        }
    }

    public function test_all_report_types_export_real_word_documents_and_log_the_format(): void
    {
        $this->seed(RoleSeeder::class);
        $admin = User::factory()->create()->assignRole('Administrator');
        $ipcr = Ipcr::factoryLike()->create(['title' => 'Editable report & review']);
        PerformanceTarget::factoryLike()->create(['targetable' => $ipcr, 'target' => 'Maintenance', 'success_indicator' => 'Maintenance <review> & café']);
        $this->actingAs($admin);
        foreach (['opcr', 'dpcr', 'upcr', 'ipcr'] as $type) {
            $this->get(route('reports.show', $type))->assertOk()->assertSee('Export Word (.docx)');
            $response = $this->get(route('reports.word', $type))->assertOk()->assertHeader('Content-Type', WordReport::MIME);
            $this->assertStringContainsString('.docx', $response->headers->get('Content-Disposition'));
            $xml = $this->documentXml($response->getContent());
            $this->assertStringContainsString('<w:tbl>', $xml);
            $this->assertStringContainsString('<w:tblHeader/>', $xml);
            if ($type === 'ipcr') {
                $this->assertStringContainsString('Maintenance &lt;review&gt; &amp; café', $xml);
                $this->assertStringContainsString('w:w="20160" w:h="12240" w:orient="landscape"', $xml);
                $this->assertStringContainsString('Comments and Recommendation for Development Purposes', $xml);
                $this->assertStringNotContainsString('>IPCR Report<', $xml);
            }
        }
        $this->assertSame(4, ReportGeneration::where('format', 'word')->count());
    }

    public function test_employee_exports_only_their_own_records_and_finished_exports_require_approval(): void
    {
        $this->seed(RoleSeeder::class);
        $employee = User::factory()->create()->assignRole('Employee');
        $own = Ipcr::factoryLike()->create(['employee' => $employee, 'success_indicators' => 'My editable indicator', 'status' => 'approved']);
        $other = Ipcr::factoryLike()->create(['upcr' => $own->upcr, 'success_indicators' => 'Private other indicator', 'status' => 'approved']);
        $draftUpcr = \App\Models\Upcr::factoryLike()->create(['dpcr' => $own->upcr->dpcr]);
        $draft = Ipcr::factoryLike()->create(['upcr' => $draftUpcr, 'employee' => $employee, 'title' => 'My draft']);
        $xml = $this->documentXml($this->actingAs($employee)->get(route('reports.word', 'ipcr'))->assertOk()->getContent());
        $this->assertStringContainsString('My editable indicator', $xml);
        $this->assertStringNotContainsString('Private other indicator', $xml);
        $final = $this->get(route('reports.finished.word', ['ipcr', $own->id]))->assertOk();
        $finalXml = $this->documentXml($final->getContent());
        $this->assertStringContainsString('w:w="20160" w:h="12240" w:orient="landscape"', $finalXml);
        $this->assertStringContainsString('MEANS OF VERIFICATION (MOV)', $finalXml);
        $entry = ReportGeneration::latest('id')->first();
        $this->assertSame('word', $entry->format);
        $this->assertSame([$own->id], $entry->record_ids);
        $this->get(route('reports.finished.word', ['ipcr', $other->id]))->assertNotFound();
        $this->get(route('reports.finished.word', ['ipcr', $draft->id]))->assertNotFound();
        $this->get(route('reports.word', 'upcr'))->assertForbidden();
        $this->get(route('reports.word', 'invalid'))->assertNotFound();
        $this->assertSame(2, ReportGeneration::where('format', 'word')->count());
    }

    public function test_supervisor_can_only_export_legacy_ipcrs_from_managed_offices(): void
    {
        $this->seed(RoleSeeder::class);
        $office = Office::factory()->create(['campus' => 6]);
        $outsideOffice = Office::factory()->create(['campus' => 6]);
        $supervisor = User::factory()->create(['office_id' => $office->id])->assignRole('Supervisor');
        $managedReport = Ipcr::factoryLike()->create([
            'employee' => User::factory()->create(['office_id' => $office->id]),
            'title' => 'Managed office report',
            'success_indicators' => 'Managed office indicator',
            'status' => Ipcr::STATUS_APPROVED,
        ]);
        $outsideReport = Ipcr::factoryLike()->create([
            'upcr' => $managedReport->upcr,
            'employee' => User::factory()->create(['office_id' => $outsideOffice->id]),
            'title' => 'Outside office report',
            'success_indicators' => 'Outside office indicator',
            'status' => Ipcr::STATUS_APPROVED,
        ]);

        $this->actingAs($supervisor);
        $this->get(route('reports.index', ['type' => 'ipcr']))->assertOk()
            ->assertSee($managedReport->title)->assertDontSee($outsideReport->title);
        $bulk = $this->get(route('reports.word', 'ipcr'))->assertOk();
        $xml = $this->documentXml($bulk->getContent());
        $this->assertStringContainsString('Managed office indicator', $xml);
        $this->assertStringNotContainsString('Outside office indicator', $xml);
        $this->assertSame([$managedReport->id], ReportGeneration::latest('id')->first()->record_ids);

        $this->get(route('reports.finished.word', ['ipcr', $managedReport->id]))->assertOk();
        $this->get(route('reports.finished.word', ['ipcr', $outsideReport->id]))->assertNotFound();
        $this->get(route('ipcrs.show', $outsideReport))->assertForbidden();
    }

    public function test_upcr_uses_the_school_form_with_linked_goal_groups_and_scoped_exports(): void
    {
        $this->seed(RoleSeeder::class);
        $office = Office::factory()->create(['campus' => 6]);
        $other = Office::factory()->create(['campus' => 6]);
        $supervisor = User::factory()->create(['office_id' => $office->id])->assignRole('Supervisor');
        $report = Upcr::factoryLike()->create(['employee' => $supervisor, 'status' => Upcr::STATUS_APPROVED]);
        $outside = Upcr::factoryLike()->create([
            'dpcr' => $report->dpcr,
            'employee' => User::factory()->create(['office_id' => $other->id]), 'status' => Upcr::STATUS_APPROVED,
        ]);
        $cycle = $report->dpcr->opcr->evaluationCycle;
        $source = TargetDocument::create([
            'created_by' => $supervisor->id, 'evaluation_cycle_id' => $cycle->id,
            'original_name' => 'planning.pdf', 'path' => 'documents/planning.pdf', 'mime_type' => 'application/pdf',
        ]);
        foreach (['Service desk', 'Network & systems'] as $goalTitle) {
            $target = OfficeTarget::create([
                'evaluation_cycle_id' => $cycle->id, 'title' => $goalTitle, 'success_indicator' => 'Complete '.$goalTitle,
                'target_value' => 1, 'unit_of_measure' => 'activity', 'weight' => 15,
                'deadline' => $cycle->periodEnd(), 'created_by' => $supervisor->id,
            ]);
            $target->offices()->attach($office->id, ['upcr_id' => $report->id, 'allocated_target_value' => 1]);
            $source->drafts()->create(['office_target_id' => $target->id, 'proposal' => ['goal_hierarchy' => [
                'category' => 'Core Functions', 'category_weight' => 30, 'goal_title' => $goalTitle,
                'goal_weight' => 15, 'objective' => 'Improve reliability',
            ]]]);
        }

        $this->actingAs($supervisor);
        $word = $this->get(route('reports.word', 'upcr'))->assertOk()->assertHeader('Content-Type', WordReport::MIME);
        $xml = $this->documentXml($word->getContent());
        $this->assertStringContainsString('w:w="20160" w:h="12240" w:orient="landscape"', $xml);
        $this->assertSame(1, substr_count($xml, 'Core Functions (30%)'));
        $this->assertStringContainsString('Service desk (15%)', $xml);
        $this->assertStringContainsString('Network &amp; systems (15%)', $xml);
        $this->assertStringContainsString('Complete Network &amp; systems', $xml);
        $this->assertStringContainsString('Improve reliability', $xml);
        $this->assertStringContainsString('Supporting Documents', $xml);
        $this->assertStringNotContainsString('(NAME OF THE USER)', $xml);
        $this->assertSame([$report->id], ReportGeneration::latest('id')->first()->record_ids);

        $this->get(route('reports.finished.word', ['upcr', $report->id]))->assertOk();
        $this->get(route('reports.finished.pdf', ['upcr', $report->id]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get(route('reports.finished.word', ['upcr', $outside->id]))->assertNotFound();
    }

    public function test_dpcr_word_and_pdf_use_the_school_form(): void
    {
        $this->seed(RoleSeeder::class);
        $admin = User::factory()->create()->assignRole('Administrator');
        $report = Dpcr::factoryLike()->create(['status' => Dpcr::STATUS_APPROVED]);
        $target = PerformanceTarget::factoryLike()->create([
            'targetable' => $report,
            'target' => 'Division objective',
            'success_indicator' => 'Complete one checklist',
        ]);
        $target->update([
            'scope_metadata' => [
                'program' => 'Systems maintenance',
                'goal_hierarchy' => ['category' => 'Core Functions', 'category_weight' => 60, 'goal_title' => 'Reliability', 'goal_weight' => 20],
            ],
        ]);

        $this->actingAs($admin);
        $response = $this->get(route('reports.finished.word', ['dpcr', $report->id]))->assertOk()->assertHeader('Content-Type', WordReport::MIME);
        $xml = $this->documentXml($response->getContent());
        $dom = new \DOMDocument;
        $dom->loadXML($xml);
        $text = $dom->documentElement->textContent;
        foreach (['DEVELOPMENT PERFORMANCE COMMITMENT AND REVIEW (DPCR)', 'Program/Project/Activity', 'Core Functions (60%)', 'Reliability (20%)',
            'Division objective', 'Systems maintenance', 'Complete one checklist', 'Total Overall Rating', 'Supporting Documents'] as $value) {
            $this->assertStringContainsString($value, $text);
        }
        $this->assertStringNotContainsString('(Target under this Objective)', $text);
        $this->assertStringContainsString('w:w="20160" w:h="12240" w:orient="landscape"', $xml);

        foreach ([route('reports.pdf', 'dpcr'), route('reports.finished.pdf', ['dpcr', $report->id])] as $url) {
            $pdf = $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringContainsString('/MediaBox [0.000 0.000 1008.000 612.000]', $pdf->getContent());
        }
    }
}
