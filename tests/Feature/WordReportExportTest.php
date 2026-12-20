<?php

namespace Tests\Feature;

use App\Models\{Dpcr, Ipcr, Office, OfficeTarget, Opcr, PerformanceTarget, ReportGeneration, TargetDocument, TargetMov, Upcr, User};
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

    public function test_ipcr_opens_with_real_target_rows_without_classification_placeholders(): void
    {
        $this->seed(RoleSeeder::class);
        $employee = User::factory()->create()->assignRole('Employee');
        $report = Ipcr::factoryLike()->create(['employee' => $employee, 'status' => 'approved']);
        PerformanceTarget::factoryLike()->create([
            'targetable' => $report, 'target' => 'Maintain campus systems',
            'success_indicator' => 'Complete one maintenance checklist',
        ]);
        $classified = PerformanceTarget::factoryLike()->create([
            'targetable' => $report, 'target' => 'Document support requests',
            'success_indicator' => 'Record resolved tickets',
        ]);
        $classified->update(['scope_metadata' => ['goal_hierarchy' => ['category' => 'Strategic Objectives', 'category_weight' => 50]]]);

        $this->actingAs($employee);
        $response = $this->get(route('reports.finished.word', ['ipcr', $report]))->assertOk();
        $dom = new \DOMDocument;
        $dom->loadXML($this->documentXml($response->getContent()));
        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
        $table = $xpath->query('//w:tbl[w:tr/w:tc/w:p/w:r/w:t = "Success Indicator"]')->item(0);
        $rows = $xpath->query('./w:tr', $table);
        $this->assertStringContainsString('Complete one maintenance checklist', $rows->item(2)->textContent);
        $this->assertSame('Strategic Objectives (50%)', $rows->item(3)->textContent);
        $this->assertStringContainsString('Record resolved tickets', $rows->item(4)->textContent);
        $this->assertStringNotContainsString('UNCLASSIFIED TARGETS', $dom->textContent);

        $this->get(route('reports.finished.pdf', ['ipcr', $report]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $snapshot = ReportGeneration::latest('id')->firstOrFail()->snapshot;
        $html = view('reports.exports.ipcr', $snapshot)->render();
        $this->assertMatchesRegularExpression('/<tr class="entry">\s*<td[^>]*>1\. Maintain campus systems/s', $html);
        $this->assertStringContainsString('<strong>Strategic Objectives (50%)</strong>', $html);
        $this->assertStringNotContainsString('UNCLASSIFIED TARGETS', $html);
    }

    public function test_supervisor_generates_a_personal_ipcr_and_can_download_managed_finished_copies(): void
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
        $personal = Ipcr::factoryLike()->create(['upcr' => $managedReport->upcr,
            'employee' => $supervisor, 'success_indicators' => 'Personal indicator']);
        $bulk = $this->get(route('reports.word', 'ipcr'))->assertOk();
        $xml = $this->documentXml($bulk->getContent());
        $this->assertStringContainsString('Personal indicator', $xml);
        $this->assertStringNotContainsString('Managed office indicator', $xml);
        $this->assertStringNotContainsString('Outside office indicator', $xml);
        $this->assertSame([$personal->id], ReportGeneration::latest('id')->first()->record_ids);

        $copy = $this->get(route('reports.finished.word', ['ipcr', $managedReport->id]))->assertOk();
        $this->assertStringContainsString('Managed office indicator', $this->documentXml($copy->getContent()));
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

    public function test_final_pcrs_roll_up_assigned_targets_with_scoped_mov_references(): void
    {
        $this->seed(RoleSeeder::class);
        $admin = User::factory()->create()->assignRole('Administrator');
        $campus = Office::factory()->activeForCampus()->create();
        $division = Office::factory()->activeForCampus()->create(['parent_office_id' => $campus->id]);
        $unit = Office::factory()->activeForCampus()->create(['parent_office_id' => $division->id]);
        $outside = Office::factory()->activeForCampus()->create();
        $staff = User::factory()->create(['office_id' => $unit->id]);
        $opcr = Opcr::factoryLike()->create(['office' => $campus, 'status' => 'approved']);
        $dpcr = Dpcr::factoryLike()->create(['opcr' => $opcr, 'employee' => User::factory()->create(['office_id' => $division->id]), 'status' => 'approved']);
        $upcr = Upcr::factoryLike()->create(['dpcr' => $dpcr, 'employee' => User::factory()->create(['office_id' => $unit->id]), 'status' => 'approved']);
        $ipcr = Ipcr::factoryLike()->create(['upcr' => $upcr, 'employee' => $staff, 'status' => 'approved']);

        $targets = collect(range(1, 14))->map(function ($index) use ($opcr, $admin, $unit, $staff) {
            $target = OfficeTarget::create([
                'evaluation_cycle_id' => $opcr->evaluation_cycle_id,
                'strategic_goal' => 'Core Functions',
                'strategic_objective' => 'Improve campus service reliability',
                'title' => sprintf('Maintenance target %02d', $index),
                'success_indicator' => 'Service checks completed',
                'target_value' => 4, 'unit_of_measure' => 'checks', 'weight' => 5,
                'deadline' => $opcr->evaluationCycle->periodEnd(), 'created_by' => $admin->id,
            ]);
            $target->offices()->attach($unit->id, ['allocated_target_value' => 4]);
            $target->assignedEmployees()->attach($staff->id, ['assigned_by' => $admin->id, 'allocated_target_value' => 4, 'completed_value' => $index === 1 ? 2 : null]);

            return $target;
        });
        $target = $targets->first();
        $planningSource = TargetDocument::create([
            'created_by' => $admin->id, 'evaluation_cycle_id' => $opcr->evaluation_cycle_id,
            'original_name' => 'survey-planning.pdf', 'path' => 'documents/survey-planning.pdf', 'mime_type' => 'application/pdf',
        ]);
        $planningSource->drafts()->create([
            'office_target_id' => $target->id,
            'proposal' => ['goal_category_reviewed' => true, 'goal_hierarchy' => ['category' => 'Student Affairs and Services', 'category_weight' => 50]],
        ]);
        $target->offices()->attach($outside->id, ['allocated_target_value' => 4]);
        foreach ([$unit->id => 'maintenance-checklist.png', $outside->id => 'private-other-office.png'] as $officeId => $name) {
            TargetMov::create([
                'office_target_id' => $target->id, 'office_id' => $officeId, 'user_id' => $staff->id,
                'path' => 'mov/'.$name, 'original_name' => $name, 'accomplishment' => 'Two checks verified.',
            ]);
        }
        $this->actingAs($admin);
        foreach (compact('opcr', 'dpcr', 'upcr', 'ipcr') as $type => $report) {
            $word = $this->get(route('reports.finished.word', [$type, $report]))->assertOk();
            $xml = $this->documentXml($word->getContent());
            $dom = new \DOMDocument;
            $dom->loadXML($xml);
            $content = $dom->textContent;
            foreach (['Improve campus service reliability', 'Maintenance target 14', 'Reported: 2 checks of 4 checks',
                'Reported: 0 checks of 4 checks', 'MOV-01', 'maintenance-checklist.png'] as $expected) {
                $this->assertStringContainsString($expected, $content, $type);
            }
            $this->assertStringNotContainsString('private-other-office.png', $content, $type);
            $this->assertSame(1, substr_count($content, 'maintenance-checklist.png'), $type);
            $this->assertStringContainsString('Student Affairs and Services (50%)', $content, $type);
            $this->get(route('reports.finished.pdf', [$type, $report]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        }

        $outsideHead = User::factory()->create(['office_id' => $outside->id])->assignRole('Unit Head');
        $this->actingAs($outsideHead)->get(route('reports.finished.word', ['opcr', $opcr]))->assertNotFound();
        $this->get(route('reports.finished.word', ['dpcr', $dpcr]))->assertNotFound();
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
