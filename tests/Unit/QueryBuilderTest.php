<?php

declare(strict_types=1);

namespace SymPress\Orm\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SymPress\Orm\EntityHydrator;
use SymPress\Orm\EntityManager;
use SymPress\Orm\Metadata\EntityClassRegistry;
use SymPress\Orm\Metadata\MetadataFactory;
use SymPress\Orm\Query\Criteria;
use SymPress\Orm\Query\QueryBuilder;
use SymPress\Orm\Tests\Fixtures\Article;
use SymPress\Orm\Tests\Fixtures\Author;
use SymPress\Orm\Tests\Fixtures\Course;
use SymPress\Orm\Tests\Fixtures\EmailLog;
use SymPress\Orm\Tests\Fixtures\MailStatus;
use SymPress\Orm\Tests\Fixtures\NumericUser;
use SymPress\Orm\Tests\Fixtures\Student;
use SymPress\Orm\Tests\Fixtures\Tenant;
use SymPress\Orm\Tests\Fixtures\TenantPost;

final class QueryBuilderTest extends TestCase
{
    public function testItCompilesEntityFieldsAndParametersToWpdbSql(): void
    {
        $metadataFactory = new MetadataFactory();
        $registry = new EntityClassRegistry($metadataFactory, classes: [EmailLog::class]);
        $entityManager = new EntityManager($metadataFactory, $registry, new EntityHydrator(), new \wpdb());

        $compiled = $entityManager
            ->createQueryBuilder()
            ->select('l')
            ->from(EmailLog::class, 'l')
            ->where('l.status = :status')
            ->setParameter('status', 'queued')
            ->orderBy('l.createdAt', 'DESC')
            ->setMaxResults(10)
            ->compile();

        self::assertSame(
            'SELECT `l`.* FROM `wp_sympress_mailer_logs` `l` WHERE `l`.`status` = %s ORDER BY `l`.`created_at` DESC LIMIT %d',
            $compiled->sql,
        );
        self::assertSame(['queued', 10], $compiled->parameters);
    }

    #[DataProvider('unsupportedDql')]
    public function testDqlSelectRejectsClausesItCannotCompile(string $dql): void
    {
        $metadataFactory = new MetadataFactory();
        $registry = new EntityClassRegistry($metadataFactory, classes: [Article::class, Author::class]);
        $entityManager = new EntityManager($metadataFactory, $registry, new EntityHydrator(), new \wpdb());

        $this->expectException(\InvalidArgumentException::class);

        $entityManager->createQuery($dql, ['n' => 'Ada', 't' => 'x'])->getSQL();
    }

    /** @return iterable<string, array{string}> */
    public static function unsupportedDql(): iterable
    {
        yield 'join with ON' => ['SELECT a FROM Article a JOIN a.author u ON u.name = :n WHERE a.title = :t'];
        yield 'misspelled WHERE' => ['SELECT a FROM Article a WHER a.title = :t'];
        yield 'LIMIT' => ['SELECT a FROM Article a LIMIT 5'];
        yield 'LIMIT after ORDER BY' => ['SELECT a FROM Article a ORDER BY a.title DESC LIMIT 5'];
        yield 'implicit join' => ['SELECT a FROM Article a, Author u WHERE u.name = :n'];
    }

    public function testDqlSelectStillCompilesJoinWithCondition(): void
    {
        $metadataFactory = new MetadataFactory();
        $registry = new EntityClassRegistry($metadataFactory, classes: [Article::class, Author::class]);
        $entityManager = new EntityManager($metadataFactory, $registry, new EntityHydrator(), new \wpdb());

        $sql = $entityManager
            ->createQuery('SELECT a FROM Article a JOIN a.author u WITH u.name = :n WHERE a.title = :t ORDER BY a.title DESC', ['n' => 'Ada', 't' => 'x'])
            ->getSQL();

        self::assertStringContainsString("`u`.`name` = 'Ada'", $sql);
        self::assertStringEndsWith("WHERE `a`.`title` = 'x' ORDER BY `a`.`title` DESC", $sql);
    }

    public function testItCompilesPositionalDqlParameters(): void
    {
        $metadataFactory = new MetadataFactory();
        $registry = new EntityClassRegistry($metadataFactory, classes: [EmailLog::class]);
        $entityManager = new EntityManager($metadataFactory, $registry, new EntityHydrator(), new \wpdb());

        $query = $entityManager->createQuery(
            'SELECT l FROM EmailLog l WHERE l.status = ?1 ORDER BY l.createdAt DESC',
            [1 => 'queued'],
        );

        self::assertSame(
            "SELECT `l`.* FROM `wp_sympress_mailer_logs` `l` WHERE `l`.`status` = 'queued' ORDER BY `l`.`created_at` DESC",
            $query->getSQL(),
        );
    }

    public function testItCompilesDqlUpdateAndDeleteQueries(): void
    {
        $metadataFactory = new MetadataFactory();
        $registry = new EntityClassRegistry($metadataFactory, classes: [EmailLog::class]);
        $database = new \wpdb();
        $entityManager = new EntityManager($metadataFactory, $registry, new EntityHydrator(), $database);

        $entityManager
            ->createQuery('UPDATE EmailLog l SET l.status = :status WHERE l.id = :id', [
                'status' => 'sent',
                'id' => 'log-1',
            ])
            ->execute();

        $entityManager
            ->createQuery('DELETE FROM EmailLog l WHERE l.id = ?1', [1 => 'log-1'])
            ->execute();

        self::assertSame(
            [
                "UPDATE `wp_sympress_mailer_logs` `l` SET `l`.`status` = 'sent' WHERE `l`.`id` = 'log-1'",
                "DELETE `l` FROM `wp_sympress_mailer_logs` `l` WHERE `l`.`id` = 'log-1'",
            ],
            $database->queries,
        );
    }

    public function testItCompilesManyToManyJoins(): void
    {
        $metadataFactory = new MetadataFactory();
        $registry = new EntityClassRegistry($metadataFactory, classes: [Student::class, Course::class]);
        $entityManager = new EntityManager($metadataFactory, $registry, new EntityHydrator(), new \wpdb());

        $compiled = $entityManager
            ->createQueryBuilder()
            ->select('s')
            ->from(Student::class, 's')
            ->join('s.courses', 'c')
            ->where('c.title = :title')
            ->setParameter('title', 'Math')
            ->compile();

        self::assertSame(
            'SELECT `s`.* FROM `wp_sympress_students` `s` INNER JOIN `wp_sympress_student_courses` `c_join` ON `s`.`id` = `c_join`.`student_id` INNER JOIN `wp_sympress_courses` `c` ON `c`.`id` = `c_join`.`course_id` WHERE `c`.`title` = %s',
            $compiled->sql,
        );
        self::assertSame(['Math'], $compiled->parameters);
    }

    public function testItExpandsArrayParametersForInExpressions(): void
    {
        $metadataFactory = new MetadataFactory();
        $registry = new EntityClassRegistry($metadataFactory, classes: [EmailLog::class]);
        $entityManager = new EntityManager($metadataFactory, $registry, new EntityHydrator(), new \wpdb());

        $compiled = $entityManager
            ->createQueryBuilder()
            ->select('l')
            ->from(EmailLog::class, 'l')
            ->where('l.status IN (:statuses)')
            ->setParameter('statuses', ['queued', 'sent'])
            ->compile();

        self::assertSame(
            'SELECT `l`.* FROM `wp_sympress_mailer_logs` `l` WHERE `l`.`status` IN (%s, %s)',
            $compiled->sql,
        );
        self::assertSame(['queued', 'sent'], $compiled->parameters);
    }

    public function testItRejectsUnsafeOrderByFragments(): void
    {
        $metadataFactory = new MetadataFactory();
        $registry = new EntityClassRegistry($metadataFactory, classes: [EmailLog::class]);
        $entityManager = new EntityManager($metadataFactory, $registry, new EntityHydrator(), new \wpdb());

        $this->expectException(\InvalidArgumentException::class);

        $entityManager
            ->createQueryBuilder()
            ->select('l')
            ->from(EmailLog::class, 'l')
            ->orderBy('l.status DESC, SLEEP(1)');
    }

    public function testDqlCompilerRejectsUnsafeOrderByFragments(): void
    {
        $metadataFactory = new MetadataFactory();
        $registry = new EntityClassRegistry($metadataFactory, classes: [EmailLog::class]);
        $entityManager = new EntityManager($metadataFactory, $registry, new EntityHydrator(), new \wpdb());

        $this->expectException(\InvalidArgumentException::class);

        $entityManager->createQuery('SELECT l FROM EmailLog l ORDER BY l.status DESC, SLEEP(1)');
    }

    public function testDqlCompilerRejectsMissingParameters(): void
    {
        $metadataFactory = new MetadataFactory();
        $registry = new EntityClassRegistry($metadataFactory, classes: [EmailLog::class]);
        $entityManager = new EntityManager($metadataFactory, $registry, new EntityHydrator(), new \wpdb());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing query parameter ":status".');

        $entityManager->createQuery('UPDATE EmailLog l SET l.status = :status');
    }

    public function testRepositoryRejectsNestedArrayParameters(): void
    {
        $metadataFactory = new MetadataFactory();
        $registry = new EntityClassRegistry($metadataFactory, classes: [EmailLog::class]);
        $entityManager = new EntityManager($metadataFactory, $registry, new EntityHydrator(), new \wpdb());

        $this->expectException(\InvalidArgumentException::class);

        // e.g. ?status[][]=x reaching findBy() unchecked; wpdb would bind the inner array as ''.
        $entityManager->getRepository(EmailLog::class)->findBy(['status' => [['x']]]);
    }

    public function testDqlCompilerRejectsUnknownFields(): void
    {
        $metadataFactory = new MetadataFactory();
        $registry = new EntityClassRegistry($metadataFactory, classes: [EmailLog::class]);
        $entityManager = new EntityManager($metadataFactory, $registry, new EntityHydrator(), new \wpdb());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown field "missing"');

        $entityManager->createQuery('DELETE FROM EmailLog l WHERE l.missing = :value', ['value' => 'x']);
    }

    public function testRepositoryRejectsUnsafeCriteriaFields(): void
    {
        $metadataFactory = new MetadataFactory();
        $registry = new EntityClassRegistry($metadataFactory, classes: [EmailLog::class]);
        $entityManager = new EntityManager($metadataFactory, $registry, new EntityHydrator(), new \wpdb());

        $this->expectException(\InvalidArgumentException::class);

        $entityManager->getRepository(EmailLog::class)->findBy([
            'status OR 1=1' => 'queued',
        ]);
    }

    public function testItCompilesCompositeJoinColumns(): void
    {
        $metadataFactory = new MetadataFactory();
        $registry = new EntityClassRegistry($metadataFactory, classes: [Tenant::class, TenantPost::class]);
        $entityManager = new EntityManager($metadataFactory, $registry, new EntityHydrator(), new \wpdb());

        $compiled = $entityManager
            ->createQueryBuilder()
            ->select('p')
            ->from(TenantPost::class, 'p')
            ->join('p.tenant', 't')
            ->where('t.name = :name')
            ->setParameter('name', 'Acme')
            ->compile();

        self::assertSame(
            'SELECT `p`.* FROM `wp_sympress_tenant_posts` `p` INNER JOIN `wp_sympress_tenants` `t` ON `p`.`tenant_id` = `t`.`tenant_id` AND `p`.`tenant_code` = `t`.`code` WHERE `t`.`name` = %s',
            $compiled->sql,
        );
        self::assertSame(['Acme'], $compiled->parameters);
    }

    public function testItCompilesRegisteredDqlFunctionsAndOutputWalkers(): void
    {
        $metadataFactory = new MetadataFactory();
        $registry = new EntityClassRegistry($metadataFactory, classes: [EmailLog::class]);
        $entityManager = new EntityManager($metadataFactory, $registry, new EntityHydrator(), new \wpdb());
        $entityManager->registerDqlFunction('DATE_YEAR', static fn (string $argument): string => 'YEAR(' . $argument . ')');
        $entityManager->addOutputWalker(static fn (string $sql): string => $sql . ' /* traced */');

        $query = $entityManager->createQuery(
            'SELECT l FROM EmailLog l WHERE DATE_YEAR(l.createdAt) = :year',
            ['year' => 2026],
        );

        self::assertSame(
            'SELECT `l`.* FROM `wp_sympress_mailer_logs` `l` WHERE YEAR(`l`.`created_at`) = 2026 /* traced */',
            $query->getSQL(),
        );
    }

    public function testLikeHelperKeepsEscapedInputAsParameter(): void
    {
        $metadata = new MetadataFactory();
        $manager = new EntityManager($metadata, new EntityClassRegistry($metadata, classes: [EmailLog::class]), new EntityHydrator(), new \wpdb());
        $compiled = $manager->createQueryBuilder()->select('e')->from(EmailLog::class, 'e')->andWhereLike('e.status', "50%_off' OR 1=1")->compile();
        self::assertStringContainsString('LIKE %s', $compiled->sql);
        self::assertStringNotContainsString('OR 1=1', $compiled->sql);
        self::assertSame(["%50\\%\\_off' OR 1=1%"], $compiled->parameters);
    }

    public function testRepositoryNullAndArrayCriteriaCompileWithoutBroadening(): void
    {
        $metadata = new MetadataFactory();
        $database = new class extends \wpdb {
            public function get_results(string $query, string|int $output = ARRAY_A): array
            {
                $this->queries[] = $query;
                return [];
            }
        };
        $manager = new EntityManager($metadata, new EntityClassRegistry($metadata, classes: [EmailLog::class]), new EntityHydrator(), $database);
        $manager->getRepository(EmailLog::class)->findBy(['payload' => null, 'status' => ['queued', 'sent']]);
        self::assertStringContainsString('`e`.`payload` IS NULL', $database->queries[0]);
        self::assertStringContainsString("`e`.`status` IN ('queued', 'sent')", $database->queries[0]);
        $manager->getRepository(EmailLog::class)->findBy(['status' => []]);
        self::assertStringContainsString('IN (NULL)', $database->queries[1]);
    }

    public function testObjectParametersBindTheirDatabaseValue(): void
    {
        $metadata = new MetadataFactory();
        $database = new class extends \wpdb {
            public function get_results(string $query, string|int $output = ARRAY_A): array
            {
                $this->queries[] = $query;
                return [];
            }
        };
        $manager = new EntityManager($metadata, new EntityClassRegistry($metadata, classes: [EmailLog::class]), new EntityHydrator(), $database);
        $now = new \DateTimeImmutable('2026-11-15 10:30:00');

        $compiled = $manager->createQueryBuilder()->select('l')->from(EmailLog::class, 'l')
            ->where('l.createdAt > :now AND l.status IN (:statuses)')
            ->setParameter('now', $now)
            ->setParameter('statuses', [MailStatus::Queued, 'sent'])
            ->compile();
        self::assertSame(['2026-11-15 10:30:00', 'queued', 'sent'], $compiled->parameters);

        $query = $manager->createQuery('UPDATE EmailLog l SET l.status = :status WHERE l.createdAt < :now', ['status' => MailStatus::Queued, 'now' => $now]);
        self::assertSame(
            "UPDATE `wp_sympress_mailer_logs` `l` SET `l`.`status` = 'queued' WHERE `l`.`created_at` < '2026-11-15 10:30:00'",
            $query->getSQL(),
        );

        $manager->getRepository(EmailLog::class)->findBy(['status' => MailStatus::Queued]);
        self::assertStringContainsString("`e`.`status` = 'queued'", $database->queries[0]);
    }

    public function testNullParametersBindSqlNullInsteadOfEmptyString(): void
    {
        $metadata = new MetadataFactory();
        $manager = new EntityManager($metadata, new EntityClassRegistry($metadata, classes: [EmailLog::class]), new EntityHydrator(), new \wpdb());

        $compiled = $manager->createQueryBuilder()->select('l')->from(EmailLog::class, 'l')
            ->where('l.status = :status AND l.id IN (:ids)')
            ->setParameter('status', null)
            ->setParameter('ids', ['a', null])
            ->compile();
        self::assertStringContainsString('`l`.`status` = NULL AND `l`.`id` IN (%s, NULL)', $compiled->sql);
        self::assertSame(['a'], $compiled->parameters);

        $query = $manager->createQuery('UPDATE EmailLog l SET l.payload = :payload WHERE l.id = :id', ['payload' => null, 'id' => 'log-1']);
        self::assertSame("UPDATE `wp_sympress_mailer_logs` `l` SET `l`.`payload` = NULL WHERE `l`.`id` = 'log-1'", $query->getSQL());
    }

    public function testUnsupportedObjectParametersAreRejected(): void
    {
        $metadata = new MetadataFactory();
        $manager = new EntityManager($metadata, new EntityClassRegistry($metadata, classes: [EmailLog::class]), new EntityHydrator(), new \wpdb());

        try {
            $manager->createQueryBuilder()->setParameter('value', new \stdClass());
            self::fail('Expected unsupported parameter to be rejected.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('stdClass', $exception->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        $manager->createQuery('DELETE FROM EmailLog l WHERE l.id = :id', ['id' => new \stdClass()]);
    }

    public function testLiteralPercentWorksTogetherWithBoundParameters(): void
    {
        $manager = $this->emailLogManager();
        $manager->registerDqlFunction('YEAR_MONTH', static fn (string $argument): string => "DATE_FORMAT({$argument}, '%Y-%m')");

        $query = $manager->createQueryBuilder()->select('l')->from(EmailLog::class, 'l')
            ->where("l.status LIKE '%sale%' AND YEAR_MONTH(l.createdAt) = :month")
            ->setParameter('month', '2026-11')
            ->getQuery();

        self::assertSame(
            "SELECT `l`.* FROM `wp_sympress_mailer_logs` `l` WHERE `l`.`status` LIKE '%sale%'"
            . " AND DATE_FORMAT(`l`.`created_at`, '%Y-%m') = '2026-11'",
            $query->getSQL(),
        );
    }

    public function testLiteralPercentStaysVerbatimWithoutParameters(): void
    {
        $compiled = $this->emailLogManager()->createQueryBuilder()->select('l')->from(EmailLog::class, 'l')
            ->where("l.status LIKE '%sale%'")
            ->compile();

        self::assertStringEndsWith("WHERE `l`.`status` LIKE '%sale%'", $compiled->sql);
        self::assertSame([], $compiled->parameters);
    }

    public function testDqlUpdateAndDeleteKeepLiteralPercent(): void
    {
        $manager = $this->emailLogManager();

        self::assertSame(
            "UPDATE `wp_sympress_mailer_logs` `l` SET `l`.`status` = 'sent' WHERE `l`.`status` LIKE 'q%'",
            $manager->createQuery("UPDATE EmailLog l SET l.status = :status WHERE l.status LIKE 'q%'", ['status' => 'sent'])->getSQL(),
        );
        self::assertSame(
            "DELETE `l` FROM `wp_sympress_mailer_logs` `l` WHERE `l`.`status` LIKE 'q%'",
            $manager->createQuery("DELETE FROM EmailLog l WHERE l.status LIKE 'q%'")->getSQL(),
        );
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function parametersAfterPercent(): iterable
    {
        yield 'string' => ['2 OR 1=1', "% '2 OR 1=1'"];
        yield 'array' => [['2 OR 1=1', '3'], "% '2 OR 1=1', '3'"];
        yield 'integer' => [2, '% 2'];
    }

    #[DataProvider('parametersAfterPercent')]
    public function testParameterDirectlyAfterPercentStaysQuoted(mixed $value, string $prepared): void
    {
        $metadata = new MetadataFactory();
        $manager = new EntityManager($metadata, new EntityClassRegistry($metadata, classes: [NumericUser::class]), new EntityHydrator(), new \wpdb());
        $table = '`wp_sympress_numeric_users` `u`';
        $where = " WHERE `u`.`id` {$prepared} = 0";

        // wpdb::prepare() leaves a %s unquoted when a % stands directly before it.
        self::assertSame(
            "SELECT `u`.* FROM {$table}{$where}",
            $manager->createQueryBuilder()->from(NumericUser::class, 'u')->where('u.id %:n = 0')->setParameter('n', $value)->getQuery()->getSQL(),
        );
        self::assertSame("SELECT `u`.* FROM {$table}{$where}", $manager->createQuery('SELECT u FROM NumericUser u WHERE u.id %?1 = 0', [1 => $value])->getSQL());
        self::assertSame(
            "UPDATE {$table} SET `u`.`name` = 'x'{$where}",
            $manager->createQuery("UPDATE NumericUser u SET u.name = 'x' WHERE u.id %:n = 0", ['n' => $value])->getSQL(),
        );
        self::assertSame("DELETE `u` FROM {$table}{$where}", $manager->createQuery('DELETE FROM NumericUser u WHERE u.id %:n = 0', ['n' => $value])->getSQL());
    }

    /** @return iterable<string, array{string, mixed, string}> */
    public static function columnComparisons(): iterable
    {
        yield 'equal' => ['l.status = :v', 0, "`l`.`status` = '0'"];
        yield 'not equal' => ['l.status <> :v', 7, "`l`.`status` <> '7'"];
        yield 'not equal, other spelling' => ['l.status!=:v', 7, "`l`.`status`!='7'"];
        yield 'null-safe equal' => ['l.status <=> :v', 7, "`l`.`status` <=> '7'"];
        yield 'false' => ['l.status = :v', false, "`l`.`status` = '0'"];
        yield 'true' => ['l.status = :v', true, "`l`.`status` = '1'"];
        yield 'list' => ['l.status in (:v)', [0, '3', true], "`l`.`status` in ('0', '3', '1')"];
        yield 'negated list with two parameters' => ['l.status NOT IN ( :v, :v )', 0, "`l`.`status` NOT IN ( '0', '0' )"];
        yield 'next to a literal' => ["l.status = :v'b'", 0, "`l`.`status` = '0' 'b'"];
        yield 'function result stays numeric' => ['LENGTH(l.status) = :v', 5, 'LENGTH(`l`.`status`) = 5'];
        yield 'function argument after a comparison stays numeric' => ['IF(l.status = :v, :v, 1) = 1', 5, "IF(`l`.`status` = '5', 5, 1) = 1"];
        yield 'order comparison stays numeric' => ['l.status > :v', 5, '`l`.`status` > 5'];
    }

    #[DataProvider('columnComparisons')]
    public function testIntegersComparedWithAColumnAreBoundAsStrings(string $predicate, mixed $value, string $prepared): void
    {
        $manager = $this->emailLogManager();

        self::assertStringEndsWith(
            ' WHERE ' . $prepared,
            $manager->createQueryBuilder()->select('l')->from(EmailLog::class, 'l')->where($predicate)->setParameter('v', $value)->getQuery()->getSQL(),
        );
        self::assertStringEndsWith(' WHERE ' . $prepared, $manager->createQuery('DELETE FROM EmailLog l WHERE ' . $predicate, ['v' => $value])->getSQL());
    }

    public function testParameterBetweenStringLiteralsStaysQuoted(): void
    {
        $manager = $this->emailLogManager();

        // wpdb::prepare() drops the quotes of '%s' and "%s", which would leave the value outside any literal.
        self::assertStringEndsWith(
            "WHERE `l`.`status` = 'a' '2 OR 1=1' 'b'",
            $manager->createQueryBuilder()->select('l')->from(EmailLog::class, 'l')
                ->where("l.status = 'a':s'b'")->setParameter('s', '2 OR 1=1')->getQuery()->getSQL(),
        );
        self::assertStringEndsWith(
            "WHERE `l`.`status` = \"a\" '2 OR 1=1' \"b\"",
            $manager->createQuery('DELETE FROM EmailLog l WHERE l.status = "a"?1"b"', [1 => '2 OR 1=1'])->getSQL(),
        );
    }

    /** @return iterable<string, array{\Closure(QueryBuilder): QueryBuilder, string}> */
    public static function combinedPredicates(): iterable
    {
        $title = '`a`.`title` = %s';
        $author = '`a`.`author_id` = %s';

        yield 'where with OR, then andWhere' => [
            static fn (QueryBuilder $builder): QueryBuilder => $builder->where('a.title = :t OR a.title = :u')->andWhere('a.author = :au'),
            "WHERE ({$title} OR {$title}) AND ({$author})",
        ];
        yield 'orWhere, then andWhere' => [
            static fn (QueryBuilder $builder): QueryBuilder => $builder->where('a.title = :t')->orWhere('a.title = :u')->andWhere('a.author = :au'),
            "WHERE (({$title}) OR ({$title})) AND ({$author})",
        ];
        yield 'andWhere after OR, then orWhere' => [
            static fn (QueryBuilder $builder): QueryBuilder => $builder->where('a.title = :t OR a.title = :u')->andWhere('a.author = :au')->orWhere('a.id = :id'),
            "WHERE (({$title} OR {$title}) AND ({$author})) OR (`a`.`id` = %s)",
        ];
        yield 'having with OR, then andHaving' => [
            static fn (QueryBuilder $builder): QueryBuilder => $builder->groupBy('a.author')->having('COUNT(a.id) = :t OR COUNT(a.id) = :u')->andHaving('MAX(a.title) = :au'),
            'HAVING (COUNT(`a`.`id`) = %s OR COUNT(`a`.`id`) = %s) AND (MAX(`a`.`title`) = %s)',
        ];
        yield 'join condition with OR' => [
            static fn (QueryBuilder $builder): QueryBuilder => $builder->join('a.author', 'au', 'au.name = :t OR au.name = :u'),
            'ON `a`.`author_id` = `au`.`id` AND (`au`.`name` = %s OR `au`.`name` = %s)',
        ];
    }

    /** @param \Closure(QueryBuilder): QueryBuilder $build */
    #[DataProvider('combinedPredicates')]
    public function testEachPredicateStaysOnePredicateWhenCombined(\Closure $build, string $sql): void
    {
        $metadata = new MetadataFactory();
        $manager = new EntityManager($metadata, new EntityClassRegistry($metadata, classes: [Article::class, Author::class]), new EntityHydrator(), new \wpdb());
        $builder = $manager->createQueryBuilder()->select('a')->from(Article::class, 'a')
            ->setParameters(['t' => 'x', 'u' => 'y', 'au' => 'author-1', 'id' => 'a-1']);

        self::assertStringContainsString($sql, $build($builder)->compile()->sql);
    }

    public function testDqlJoinConditionAndCriteriaStayOnePredicate(): void
    {
        $metadata = new MetadataFactory();
        $database = new class extends \wpdb {
            public function get_results(string $query, string|int $output = ARRAY_A): array
            {
                $this->queries[] = $query;
                return [];
            }
        };
        $manager = new EntityManager($metadata, new EntityClassRegistry($metadata, classes: [Article::class, Author::class]), new EntityHydrator(), $database);

        self::assertSame(
            'SELECT `a`.* FROM `wp_sympress_articles` `a` INNER JOIN `wp_sympress_authors` `au` ON `a`.`author_id` = `au`.`id`'
            . " AND (`au`.`name` = 'A' OR `au`.`name` = 'B')",
            $manager->createQuery('SELECT a FROM Article a JOIN a.author au WITH au.name = :n OR au.name = :m', ['n' => 'A', 'm' => 'B'])->getSQL(),
        );

        $manager->getRepository(Article::class)->matching(
            Criteria::create()->where('e.title = :t OR e.title = :u')->andWhere('e.author = :au')->setParameters(['t' => 'x', 'u' => 'y', 'au' => 'author-1']),
        );
        self::assertSame(
            "SELECT `e`.* FROM `wp_sympress_articles` `e` WHERE (`e`.`title` = 'x' OR `e`.`title` = 'y') AND (`e`.`author_id` = 'author-1')",
            $database->queries[0],
        );
    }

    public function testSelectParametersAreBoundBeforeWhereParameters(): void
    {
        $compiled = $this->emailLogManager()->createQueryBuilder()
            ->select('l.id', 'CONCAT(l.status, :suffix)')
            ->from(EmailLog::class, 'l')
            ->where('l.status = :status')
            ->setParameters(['status' => 'queued', 'suffix' => '!'])
            ->compile();

        self::assertSame(
            'SELECT `l`.`id`, CONCAT(`l`.`status`, %s) FROM `wp_sympress_mailer_logs` `l` WHERE `l`.`status` = %s',
            $compiled->sql,
        );
        self::assertSame(['!', 'queued'], $compiled->parameters);
    }

    public function testMaxResultsOfZeroLimitsToNoRows(): void
    {
        $compiled = $this->emailLogManager()->createQueryBuilder()->select('l')->from(EmailLog::class, 'l')
            ->setMaxResults(0)
            ->compile();

        self::assertStringEndsWith('LIMIT %d', $compiled->sql);
        self::assertSame([0], $compiled->parameters);
    }

    private function emailLogManager(): EntityManager
    {
        $metadata = new MetadataFactory();

        return new EntityManager($metadata, new EntityClassRegistry($metadata, classes: [EmailLog::class]), new EntityHydrator(), new \wpdb());
    }
}
