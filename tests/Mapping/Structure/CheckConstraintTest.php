<?php

declare(strict_types=1);

namespace Flytachi\Winter\Ppa\Tests\Mapping\Structure;

use Flytachi\Winter\Ppa\Mapping\Structure\CheckConstraint;
use Flytachi\Winter\Ppa\Mapping\Structure\StructureInterface;
use PHPUnit\Framework\TestCase;

final class CheckConstraintTest extends TestCase
{
    public function test_implements_structure_interface(): void
    {
        self::assertInstanceOf(StructureInterface::class, new CheckConstraint('x > 0'));
    }

    public function test_explicit_name_used_verbatim(): void
    {
        $sql = (new CheckConstraint('age >= 18', name: 'chk_adult'))->toSql('users');
        self::assertSame('ALTER TABLE users ADD CONSTRAINT chk_adult CHECK (age >= 18)', $sql);
    }

    public function test_auto_name_uses_md5_of_expression_for_table_without_schema(): void
    {
        $expression = 'age >= 18';
        $expected = 'ALTER TABLE users ADD CONSTRAINT chk_users_' . md5($expression) . ' CHECK (age >= 18)';
        self::assertSame($expected, (new CheckConstraint($expression))->toSql('users'));
    }

    public function test_auto_name_uses_table_part_after_dot_for_schema_qualified_table(): void
    {
        $expression = "status IN ('active', 'inactive')";
        $expected = 'ALTER TABLE public.users ADD CONSTRAINT chk_users_'
            . md5($expression) . " CHECK (status IN ('active', 'inactive'))";
        self::assertSame($expected, (new CheckConstraint($expression))->toSql('public.users'));
    }

    public function test_same_expression_produces_stable_auto_name(): void
    {
        $a = (new CheckConstraint('age > 0'))->toSql('users');
        $b = (new CheckConstraint('age > 0'))->toSql('users');
        self::assertSame($a, $b);
    }

    public function test_dialect_parameter_is_currently_ignored_in_output(): void
    {
        // CheckConstraint emits the same SQL for any dialect — it's expressed
        // entirely via ALTER TABLE / ADD CONSTRAINT, common to mysql and pgsql.
        $mysql = (new CheckConstraint('age > 0', name: 'chk'))->toSql('users', 'mysql');
        $pgsql = (new CheckConstraint('age > 0', name: 'chk'))->toSql('users', 'pgsql');
        self::assertSame($mysql, $pgsql);
    }

    public function test_invalid_explicit_name_throws_at_construction(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new CheckConstraint('age > 0', name: 'bad-name');
    }

    /**
     * PostgreSQL cuts an identifier at 63 bytes without a word: the constraint was made under
     * a name the model did not have, and the check after the version failed it. Regression:
     * chk_transaction_refund_products_<md5> is 64.
     */
    public function test_auto_name_over_postgres_limit_is_shortened_to_63(): void
    {
        $sql = (new CheckConstraint('condition IN (1, 2)'))->toSql('rcore.transaction_refund_products', 'pgsql');
        $name = self::nameOf($sql);
        self::assertSame(63, strlen($name));
        self::assertStringStartsWith('chk_transaction_refund_products_', $name);
    }

    public function test_shortened_names_of_two_expressions_differ(): void
    {
        $a = self::nameOf((new CheckConstraint('a > 0'))->toSql('transaction_refund_products', 'pgsql'));
        $b = self::nameOf((new CheckConstraint('b > 0'))->toSql('transaction_refund_products', 'pgsql'));
        self::assertNotSame($a, $b);
    }

    public function test_auto_name_within_limit_is_unchanged(): void
    {
        $expression = 'age >= 18';
        $sql = (new CheckConstraint($expression))->toSql('transaction_sale_products', 'pgsql');
        self::assertSame('chk_transaction_sale_products_' . md5($expression), self::nameOf($sql));
    }

    public function test_mysql_limit_is_64(): void
    {
        $sql = (new CheckConstraint('x > 0'))->toSql('transaction_refund_products', 'mysql');
        self::assertSame('chk_transaction_refund_products_' . md5('x > 0'), self::nameOf($sql));
        self::assertSame(64, strlen(self::nameOf($sql)));
    }

    private static function nameOf(string $sql): string
    {
        preg_match('/ADD CONSTRAINT (\w+)/', $sql, $m);
        return $m[1];
    }
}
