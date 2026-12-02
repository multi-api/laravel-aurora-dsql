<?php

namespace Multiapi\LaravelAuroraDsql\Tests\Unit;

use LogicException;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * An update or delete with limit() or join() matches rows by primary key, not by ctid (which DSQL cannot read).
 */
class UpdateDeleteWithoutCtidTest extends TestCase
{
    private const PK_LOOKUP = 'from pg_constraint';

    private function connection(array $keys = ['id'], string $prefix = ''): RecordingDsqlConnection
    {
        return new RecordingDsqlConnection(
            rows: [self::PK_LOOKUP => array_map(fn (string $key) => (object) ['attname' => $key], $keys)],
            prefix: $prefix,
        );
    }

    /** @return list<string> the statements run, without the primary key lookup */
    private function writes(RecordingDsqlConnection $connection): array
    {
        return array_values(array_filter($connection->ran, fn (string $sql) => ! str_contains($sql, self::PK_LOOKUP)));
    }

    #[Test]
    public function update_with_limit_uses_the_primary_key(): void
    {
        $db = $this->connection();

        $db->table('employers')->where('rut', '1-9')->orderBy('created_at')->limit(1)->update(['legal_name' => 'Acme']);

        $this->assertSame([
            'update "employers" set "legal_name" = ? where ("id") in (select "employers"."id" from "employers" '
            .'where "rut" = ? order by "created_at" asc limit 1) Acme,1-9',
        ], $this->writes($db));
        $this->assertStringContainsString('where c.conrelid = ?::regclass', $db->ran[0]);
        $this->assertStringEndsWith(' "employers"', $db->ran[0]);
    }

    #[Test]
    public function update_with_join_and_alias_selects_the_key_through_the_alias(): void
    {
        $db = $this->connection();

        $db->table('employees as e')
            ->join('employers as r', 'r.id', '=', 'e.employer_id')
            ->where('r.rut', '1-9')
            ->update(['e.active' => false]);

        $this->assertSame([
            'update "employees" as "e" set "active" = ? where ("id") in (select "e"."id" from "employees" as "e" '
            .'inner join "employers" as "r" on "r"."id" = "e"."employer_id" where "r"."rut" = ?) ,1-9',
        ], $this->writes($db));
        $this->assertStringEndsWith(' "employees"', $db->ran[0]);
    }

    #[Test]
    public function delete_with_limit_uses_the_primary_key(): void
    {
        $db = $this->connection();

        $db->table('logs')->where('level', 'debug')->orderBy('id')->limit(100)->delete();

        $this->assertSame([
            'delete from "logs" where ("id") in (select "logs"."id" from "logs" where "level" = ? order by "id" asc limit 100) debug',
        ], $this->writes($db));
    }

    #[Test]
    public function delete_with_join_uses_the_primary_key(): void
    {
        $db = $this->connection();

        $db->table('employees')
            ->join('employers', 'employers.id', '=', 'employees.employer_id')
            ->where('employers.rut', '1-9')
            ->delete();

        $this->assertSame([
            'delete from "employees" where ("id") in (select "employees"."id" from "employees" '
            .'inner join "employers" on "employers"."id" = "employees"."employer_id" where "employers"."rut" = ?) 1-9',
        ], $this->writes($db));
    }

    #[Test]
    public function a_composite_primary_key_is_matched_as_a_row(): void
    {
        $db = $this->connection(['role_id', 'user_id']);

        $db->table('role_user as ru')->where('ru.role_id', 3)->limit(1)->delete();

        $this->assertSame([
            'delete from "role_user" as "ru" where ("role_id", "user_id") in '
            .'(select "ru"."role_id", "ru"."user_id" from "role_user" as "ru" where "ru"."role_id" = ? limit 1) 3',
        ], $this->writes($db));
    }

    #[Test]
    public function schema_and_prefix_are_part_of_the_lookup(): void
    {
        $db = $this->connection(prefix: 'app_');

        $db->table('payroll.items')->limit(1)->delete();

        $this->assertStringEndsWith(' "payroll"."app_items"', $db->ran[0]);
        $this->assertSame([
            'delete from "payroll"."app_items" where ("id") in (select "payroll"."app_items"."id" from "payroll"."app_items" limit 1)',
        ], $this->writes($db));
    }

    #[Test]
    public function update_or_insert_works_and_the_key_is_read_once_per_table(): void
    {
        $db = new RecordingDsqlConnection(rows: [
            self::PK_LOOKUP => [(object) ['attname' => 'id']],
            'select exists' => [(object) ['exists' => true]],
        ]);

        $db->table('employers')->updateOrInsert(['rut' => '1-9'], ['legal_name' => 'Acme']);
        $db->table('employers')->updateOrInsert(['rut' => '2-7'], ['legal_name' => 'Beta']);

        $this->assertCount(1, array_filter($db->ran, fn (string $sql) => str_contains($sql, self::PK_LOOKUP)));
        $this->assertContains(
            'update "employers" set "legal_name" = ? where ("id") in (select "employers"."id" from "employers" where ("rut" = ?) limit 1) Beta,2-7',
            $db->ran,
        );
    }

    #[Test]
    public function a_table_without_primary_key_fails_with_a_clear_error(): void
    {
        $db = $this->connection([]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Table [events] has no primary key');

        $db->table('events')->limit(1)->delete();
    }

    #[Test]
    public function update_and_delete_without_limit_or_join_are_unchanged(): void
    {
        $db = $this->connection();

        $db->table('employers')->where('rut', '1-9')->update(['legal_name' => 'Acme']);
        $db->table('employers')->where('rut', '1-9')->delete();

        $this->assertSame([
            'update "employers" set "legal_name" = ? where "rut" = ? Acme,1-9',
            'delete from "employers" where "rut" = ? 1-9',
        ], $db->ran);
    }
}
