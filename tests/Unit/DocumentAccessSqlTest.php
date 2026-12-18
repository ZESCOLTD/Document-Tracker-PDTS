<?php

use App\Models\PdtsDocument;
use App\Models\User;
use App\Services\Documents\DocumentAccess;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Foundation\Application;
use Yajra\Oci8\Oci8Connection;
use Yajra\Oci8\Query\Grammars\OracleGrammar;

it('preserves document access restrictions when compiling copied recipients', function (string $driver, int $userId) {
    $previousContainer = Container::getInstance();
    $previousResolver = Model::getConnectionResolver();
    $application = new Application(dirname(__DIR__, 2));
    $application->instance('config', new Repository);

    try {
        $connection = $this->getMockBuilder($driver === 'oracle' ? Oci8Connection::class : Connection::class)
            ->setConstructorArgs([null, 'testing', '', ['driver' => $driver]])
            ->onlyMethods(['select', 'getPdo'])->getMock();
        $connection->expects($this->never())->method('select');
        $connection->expects($this->never())->method('getPdo');
        $connection->setQueryGrammar($driver === 'oracle'
            ? new OracleGrammar($connection)
            : new MySqlGrammar($connection));
        $resolver = new ConnectionResolver(['testing' => $connection]);
        $resolver->setDefaultConnection('testing');
        Model::setConnectionResolver($resolver);

        $user = new User;
        $user->id = $userId;
        $query = (new DocumentAccess)->onlyInvolved(PdtsDocument::query(), $user)
            ->where('registered_at', '>=', '2026-11-18 13:00:54')
            ->where('registered_at', '<', '2026-12-18 13:00:54');
        $sql = strtolower(str_replace('`', '"', $query->toSql()));
        $bindings = $query->getBindings();

        expect($sql)->toContain(
            'where ("pdts_documents"."registered_by" = ? or "pdts_documents"."signatory_id" = ? or ("pdts_documents"."status" != ? and (',
            '"pdts_documents"."current_custodian_id" = ? or "pdts_documents"."recipient_user_id" = ?',
            '"sender_id" = ? or "recipient_id" = ? or "messenger_id" = ?',
            '"revoked_at" is null',
            '"starts_at" <= ?',
            '("expires_at" is null or "expires_at" > ?)',
            '"can_receive" = ? and "delegate_user_id" = ?',
            'and "registered_at" >= ? and "registered_at" < ?',
        )->and(array_slice($bindings, 0, 5))->toBe([$userId, $userId, 'draft', $userId, $userId])
            ->and(array_slice($bindings, 7, 3))->toBe([$userId, $userId, $userId])
            ->and(array_slice($bindings, 12))->toBe([true, $userId, '2026-11-18 13:00:54', '2026-12-18 13:00:54']);

        if ($driver === 'oracle') {
            expect($sql)->toContain('or json_exists("pdts_documents"."cc_user_ids", \'$[*]?(@ == $numericid || @ == $stringid)\' passing cast(? as number) as "numericid", cast(? as varchar2(40)) as "stringid" false on error)')
                ->not->toContain('json_table')
                ->and(substr_count($sql, 'json_exists('))->toBe(1)
                ->and(array_slice($bindings, 5, 2))->toBe([$userId, (string) $userId]);
        } else {
            expect(substr_count($sql, 'json_contains('))->toBe(2)
                ->and($sql)->not->toContain('json_exists')
                ->and(array_slice($bindings, 5, 2))->toBe([json_encode($userId), json_encode((string) $userId)]);
        }
    } finally {
        if ($previousResolver) {
            Model::setConnectionResolver($previousResolver);
        } else {
            Model::unsetConnectionResolver();
        }
        Container::setInstance($previousContainer);
    }
})->with(['oracle', 'mysql'])->with([1, 17, 117]);
