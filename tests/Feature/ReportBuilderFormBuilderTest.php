<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReportBuilderFormBuilderTest extends TestCase
{
    private const SECRET = 'SECRET-123456';

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('rb_employees')->insert([
            ['name' => 'Ann', 'dept' => 'Ops', 'secret_salary' => self::SECRET, 'cost' => '777.77', 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'Ben', 'dept' => 'Fin', 'secret_salary' => self::SECRET, 'cost' => '777.77', 'created_at' => now(), 'updated_at' => now()],
        ]);
        Storage::fake(config('advanced-reports.export.disk') ?: config('filesystems.default'));
        config(['advanced-reports.export.queue.connection' => 'sync']);
    }

    private function admin()
    {
        return $this->userWith(['FormBuilder.DataSources.Create', 'FormBuilder.DataSources.View', 'Reports.Sources.Connect',
            'Reports.Sources.View', 'Reports.Reports.Create']);
    }

    private function connect($admin, int $dsId): string
    {
        $key = $this->as($admin, 'POST', 'api/advanced-reports/sources/connect', ['data_source_id' => $dsId])
            ->assertCreated()->json('source_key');
        $this->assertSame("dynamic:$dsId", $key);

        return $key;
    }

    private function report($admin, string $key, array $fields): string
    {
        $cols = array_map(fn ($f) => ['field' => $f, 'label' => ucfirst($f)], $fields);

        return $this->as($admin, 'POST', 'api/advanced-reports/reports', [
            'name' => 'Employees', 'code' => 'emp_'.uniqid(), 'data_source' => $key,
            'definition' => ['name' => 'Employees', 'data_source' => $key, 'columns' => $cols],
        ])->assertCreated()->json('data.uuid');
    }

    private function xlsxRows($res, bool $withSheet = false): array
    {
        $this->assertSame(200, $res->baseResponse->getStatusCode(), substr((string) $res->baseResponse->getContent(), 0, 300));
        $file = $res->baseResponse instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse
            ? $res->baseResponse->getFile()->getPathname()
            : tap(tempnam(sys_get_temp_dir(), 'x'), fn ($p) => file_put_contents($p, $res->streamedContent() ?: $res->getContent()));
        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($file)->getActiveSheet();
        $rows = $sheet->toArray(null, false, false);

        return $withSheet ? [$rows, $sheet] : $rows;
    }

    /** laravel-form-builder data sources support MySQL/PostgreSQL only (DatabaseDriverResolver). */
    private function requireFormBuilderDriver(): void
    {
        if (! in_array($this->driver(), ['mysql', 'pgsql'], true)) {
            $this->markTestSkipped('laravel-form-builder data sources need MySQL or PostgreSQL');
        }
    }

    public function test_builder_routes_require_permissions(): void
    {
        $nobody = $this->userWith(['System.Users.Edit']);
        $this->as($nobody, 'POST', 'api/data-source', ['name' => 'x'])->assertForbidden();
        $this->as($nobody, 'POST', 'api/advanced-reports/reports', ['name' => 'x'])->assertForbidden();
        $this->as($nobody, 'POST', 'api/advanced-reports/sources/connect', ['data_source_id' => 1])->assertForbidden();
    }

    public function test_report_over_form_builder_source_preview_and_export_do_not_leak_hidden_column(): void
    {
        $this->requireFormBuilderDriver();
        $admin = $this->admin();
        $ds = $this->as($admin, 'POST', 'api/data-source', [
            'name' => 'rb-employees', 'use_custom_query' => false, 'table_name' => 'rb_employees',
            'columns' => ['id', 'name', 'dept', 'cost'], 'response_type' => 'array',
        ])->assertCreated()->json();
        $this->assertNotContains('secret_salary', $ds['columns']);

        $key = $this->connect($admin, (int) $ds['id']);
        $schema = $this->as($admin, 'GET', "api/advanced-reports/sources/$key/schema")->assertOk();
        $this->assertNotContains('secret_salary', array_column($schema->json('fields'), 'key'));

        // a report that asks for the hidden column must be rejected at run time
        $bad = $this->report($admin, $key, ['id', 'secret_salary']);
        $this->assertSame(422, $this->as($admin, 'POST', "api/advanced-reports/reports/$bad/preview", ['parameters' => (object) []])->status());

        $uuid = $this->report($admin, $key, ['id', 'name']);
        $prev = $this->as($admin, 'POST', "api/advanced-reports/reports/$uuid/preview", ['parameters' => (object) []])->assertOk();
        $this->assertSame(2, $prev->json('row_count'));
        $this->assertSame(['id', 'name'], array_keys($prev->json('rows.0')));
        $this->assertStringNotContainsString(self::SECRET, $prev->getContent());

        $csv = $this->as($admin, 'POST', "api/advanced-reports/reports/$uuid/export", ['format' => 'csv', 'queued' => false])->assertOk();
        $body = $csv->streamedContent() ?: $csv->getContent();
        $this->assertStringContainsString('Ann', $body);
        $this->assertStringNotContainsString(self::SECRET, $body);

        // XLSX: only the report's columns, under their headers, no hidden column
        $rows = $this->xlsxRows($this->as($admin, 'POST', "api/advanced-reports/reports/$uuid/export", ['format' => 'xlsx', 'queued' => false]));
        $this->assertSame(['Id', 'Name'], $rows[0]);
        $this->assertSame(['Ann', 'Ben'], array_column(array_slice($rows, 1), 1));
        $this->assertStringNotContainsString(self::SECRET, json_encode($rows));

        // JSON: selected columns only; unselected `cost` absent; drilldown-referenced `id` kept; hidden column never
        $dd = $this->as($admin, 'POST', 'api/advanced-reports/reports', [
            'name' => 'EmpDD', 'code' => 'empdd_'.uniqid(), 'data_source' => $key,
            'definition' => ['name' => 'EmpDD', 'data_source' => $key, 'columns' => [['field' => 'name', 'label' => 'Name']],
                'sorts' => [['field' => 'name', 'direction' => 'asc']],
                'drilldowns' => [['trigger' => 'name', 'type' => 'url', 'target' => '/employees',
                    'parameters' => ['id' => '{{row.id}}', 's' => '{{row.secret_salary}}']]]],
        ])->assertCreated()->json('data.uuid');
        $json = $this->as($admin, 'POST', "api/advanced-reports/reports/$dd/export", ['format' => 'json', 'queued' => false]);
        $this->assertSame(200, $json->baseResponse->getStatusCode(), substr((string) $json->baseResponse->getContent(), 0, 300));
        $body = $json->baseResponse instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse
            ? file_get_contents($json->baseResponse->getFile()->getPathname())
            : ($json->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse ? $json->streamedContent() : $json->getContent());
        $rows = json_decode($body, true)['rows'] ?? null;
        $this->assertIsArray($rows, substr($body, 0, 300));
        $this->assertSame(['name', 'id'], array_keys($rows[0]), json_encode($rows[0]));
        $this->assertSame(['Ann', 'Ben'], array_column($rows, 'name'));
        $this->assertStringNotContainsString('777.77', $body);
        $this->assertStringNotContainsString(self::SECRET, $body);

        $q = $this->as($admin, 'POST', "api/advanced-reports/reports/$uuid/export", ['format' => 'csv', 'queued' => true])->assertStatus(202);
        $dl = $this->as($admin, 'GET', 'api/advanced-reports/exports/'.$q->json('export_uuid').'/download')->assertOk();
        $body = $dl->streamedContent() ?: $dl->getContent();
        $this->assertStringContainsString('Ben', $body);
        $this->assertStringNotContainsString(self::SECRET, $body);
    }

    public function test_sync_json_export_works(): void
    {
        $this->requireFormBuilderDriver();
        $admin = $this->admin();
        $ds = $this->as($admin, 'POST', 'api/data-source', [
            'name' => 'rb-employees-json', 'use_custom_query' => false, 'table_name' => 'rb_employees', 'columns' => ['id', 'name'],
        ])->assertCreated()->json('id');
        $uuid = $this->report($admin, $this->connect($admin, (int) $ds), ['id', 'name']);
        $res = $this->as($admin, 'POST', "api/advanced-reports/reports/$uuid/export", ['format' => 'json', 'queued' => false]);
        $this->assertSame(200, $res->status(), substr($res->getContent(), 0, 300));
    }

    public function test_imported_data_source_cannot_alias_hidden_column_into_report(): void
    {
        $admin = $this->admin();
        $imp = $this->as($admin, 'POST', 'api/data-source/import', ['rows' => [[
            'name' => 'rb-employees-imp', 'use_custom_query' => false, 'table_name' => 'rb_employees',
            'columns' => ['id', 'secret_salary as name'],
        ]]]);
        $ds = DB::table('data_sources')->where('name', 'rb-employees-imp')->first();
        // NOTE: form-builder import accepts the aliased column (no validateTableSelection on import).
        if (! $ds) {
            $this->assertNotSame(1, (int) $imp->json('inserted'), $imp->getContent()); // rejected: good

            return;
        }
        // report-builder side: the adapter exposes the raw column string as a field key
        $key = $this->connect($admin, (int) $ds->id);
        $fields = array_column($this->as($admin, 'GET', "api/advanced-reports/sources/$key/schema")->json('fields'), 'key');
        $uuid = $this->report($admin, $key, $fields);
        $prev = $this->as($admin, 'POST', "api/advanced-reports/reports/$uuid/preview", ['parameters' => (object) []]);
        $this->assertStringNotContainsString(self::SECRET, $prev->getContent(), 'report-builder: hidden column leaked via imported alias; fields='.json_encode($fields));
    }

    public function test_schedule_run_mails_export_attachment_without_hidden_column(): void
    {
        $this->requireFormBuilderDriver();
        $admin = $this->userWith(['FormBuilder.DataSources.Create', 'Reports.Sources.Connect', 'Reports.Sources.View',
            'Reports.Reports.Create', 'Reports.Reports.Export', 'Reports.Schedules.Create', 'Reports.Schedules.View']);
        $ds = $this->as($admin, 'POST', 'api/data-source', [
            'name' => 'rb-employees-sched', 'use_custom_query' => false, 'table_name' => 'rb_employees', 'columns' => ['id', 'name'],
        ])->assertCreated()->json('id');
        $uuid = $this->report($admin, $this->connect($admin, (int) $ds), ['id', 'name']);

        $this->as($this->userWith(['Reports.Schedules.View']), 'POST', 'api/advanced-reports/schedules', ['report' => $uuid])->assertForbidden();
        $this->as($admin, 'POST', 'api/advanced-reports/schedules', [
            'report' => $uuid, 'name' => 'Daily', 'cron_expression' => '* * * * *', 'format' => 'csv', 'recipients' => ["bad\r\n@x"],
        ])->assertStatus(422);
        $this->as($admin, 'POST', 'api/advanced-reports/schedules', [
            'report' => $uuid, 'name' => 'Daily', 'cron_expression' => '* * * * *', 'format' => 'csv', 'recipients' => ['boss@example.test'],
        ])->assertCreated();

        $this->travel(2)->minutes();
        $this->artisan('advanced-reports:run-schedules')->assertSuccessful(); // queue=sync -> job runs inline
        $msgs = app('mail.manager')->mailer()->getSymfonyTransport()->messages();
        $this->assertCount(1, $msgs, 'scheduled report not mailed');
        $mail = $msgs[0]->getOriginalMessage();
        $this->assertSame('boss@example.test', $mail->getTo()[0]->getAddress());
        $att = $mail->getAttachments();
        $this->assertCount(1, $att);
        $csv = $att[0]->getBody();
        $this->assertStringContainsString('Ann', $csv);
        $this->assertStringNotContainsString(self::SECRET, $csv);

        $this->artisan('advanced-reports:run-schedules')->assertSuccessful(); // same slot: no second mail
        $this->assertCount(1, app('mail.manager')->mailer()->getSymfonyTransport()->messages());
    }

    public function test_decimal_24_2_filter_is_exact_and_xlsx_keeps_value_as_text(): void
    {
        $this->requireFormBuilderDriver();
        // neighbours collapse to the same double: a float-bound filter would return all three
        foreach (['123456789012345.66', '123456789012345.67', '123456789012345.68'] as $i => $v) {
            DB::table('rb_employees')->insert(['name' => "Dec$i", 'dept' => 'Dec', 'secret_salary' => self::SECRET,
                'amount_exact' => $v, 'created_at' => now(), 'updated_at' => now()]);
        }
        $admin = $this->userWith(['FormBuilder.DataSources.Create', 'Reports.Sources.Connect', 'Reports.Sources.View',
            'Reports.Reports.Create', 'Reports.Reports.Export']);
        $ds = $this->as($admin, 'POST', 'api/data-source', [
            'name' => 'rb-employees-dec', 'use_custom_query' => false, 'table_name' => 'rb_employees', 'columns' => ['id', 'name', 'amount_exact'],
        ])->assertCreated()->json('id');
        $key = $this->connect($admin, (int) $ds);
        $uuid = $this->as($admin, 'POST', 'api/advanced-reports/reports', [
            'name' => 'Dec', 'code' => 'dec_'.uniqid(), 'data_source' => $key,
            'definition' => ['name' => 'Dec', 'data_source' => $key,
                'columns' => [['field' => 'name', 'label' => 'Name'], ['field' => 'amount_exact', 'label' => 'Amount', 'format' => 'decimal']],
                'filters' => [['field' => 'amount_exact', 'operator' => '=', 'value' => '123456789012345.67']]],
        ])->assertCreated()->json('data.uuid');

        $prev = $this->as($admin, 'POST', "api/advanced-reports/reports/$uuid/preview", ['parameters' => (object) []]);
        $this->assertSame(200, $prev->status(), substr($prev->getContent(), 0, 300));
        $this->assertSame(1, $prev->json('row_count'), $prev->getContent());
        $this->assertSame('Dec1', $prev->json('rows.0.name'));
        $this->assertStringContainsString('123456789012345.67', $prev->getContent());

        [$rows, $sheet] = $this->xlsxRows($this->as($admin, 'POST', "api/advanced-reports/reports/$uuid/export", ['format' => 'xlsx', 'queued' => false]), true);
        $this->assertCount(2, $rows, 'header + exactly one data row');
        // exact value written as text, not a lossy float
        $col = array_search('123456789012345.67', $rows[1], true);
        $this->assertNotFalse($col, 'exact decimal text missing: '.json_encode($rows[1]));
        $cell = $sheet->getCell([$col + 1, 2]);
        $this->assertSame(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING, $cell->getDataType());
        // values must sit under their report headers (CsvRenderer projects to columns; ExcelRenderer must too)
        $this->assertSame(['Name' => 'Dec1', 'Amount' => '123456789012345.67'], array_combine(array_slice($rows[0], 0, 2), array_slice($rows[1], 0, 2)),
            'xlsx row not projected to report columns: '.json_encode($rows));
    }
}
