<?php

use Illuminate\Container\Container;
use Illuminate\Database\Schema\Builder;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Yajra\Oci8\Oci8Connection;
use Yajra\Oci8\Schema\Grammars\OracleGrammar;
use Yajra\Oci8\Schema\OracleBlueprint;

it('compiles document foreign keys for Oracle without unsupported delete actions', function (string $file, string $method, string $table, int $foreignKeys) {
    $previousContainer = Container::getInstance();
    $previousFacade = Facade::getFacadeApplication();
    $application = new Application(dirname(__DIR__, 2));
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($application);

    try {
        $connection = $this->createMock(Oci8Connection::class);
        $connection->method('getSchemaGrammar')->willReturn(new OracleGrammar($connection));
        $connection->method('getMaxLength')->willReturn(30);
        $connection->method('getSchemaPrefix')->willReturn('');
        $connection->method('getTablePrefix')->willReturn('');
        $connection->expects($this->never())->method('getPdo');
        $connection->expects($this->never())->method('statement');
        $connection->expects($this->never())->method('select');

        $statements = [];
        $schema = $this->createMock(Builder::class);
        $schema->expects($this->once())->method($method)
            ->with($table, $this->isInstanceOf(Closure::class))
            ->willReturnCallback(function (string $table, Closure $callback) use ($connection, $method, &$statements): void {
                $blueprint = new OracleBlueprint($connection, $table);
                if ($method === 'create') {
                    $blueprint->create();
                }
                $callback($blueprint);
                $statements = $blueprint->toSql();
            });
        Schema::swap($schema);

        $migration = require dirname(__DIR__, 2).'/database/migrations/'.$file;
        $migration->up();

        $sql = strtolower(implode("\n", $statements));
        $operation = $method === 'create' ? 'create' : 'alter';
        expect($sql)->toContain($operation.' table "'.$table.'"', 'references "users"')
            ->not->toContain('on delete restrict', 'on delete no action', 'on delete cascade', 'on delete set null')
            ->and(substr_count($sql, 'foreign key'))->toBe($foreignKeys);
    } finally {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($previousFacade);
        Container::setInstance($previousContainer);
    }
})->with([
    'documents' => ['2026_11_09_100200_create_pdts_documents_table.php', 'create', 'pdts_documents', 3],
    'attachments' => ['2026_11_09_100300_create_pdts_document_attachments_table.php', 'create', 'pdts_document_attachments', 2],
    'audit logs' => ['2026_11_09_100400_create_pdts_document_audit_logs_table.php', 'create', 'pdts_document_audit_logs', 2],
    'movements' => ['2026_11_10_100000_create_pdts_document_movements_table.php', 'create', 'pdts_document_movements', 5],
    'completion' => ['2026_11_10_110200_add_completion_fields_to_pdts_documents_table.php', 'table', 'pdts_documents', 1],
]);

it('does not declare delete actions that Oracle cannot express', function (string $file) {
    expect(file_get_contents($file))->not->toMatch('/->\s*(?:restrictOnDelete|noActionOnDelete)\s*\(|->\s*onDelete\s*\(\s*[\'"](?:restrict|no action)[\'"]/i');
})->with(fn () => array_map(fn (string $file) => [$file], glob(dirname(__DIR__, 2).'/database/migrations/*.php')));
