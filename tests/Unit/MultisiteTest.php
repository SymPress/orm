<?php

declare(strict_types=1);

namespace SymPress\Orm\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SymPress\Orm\Cache\ArrayCache;
use SymPress\Orm\EntityHydrator;
use SymPress\Orm\EntityManager;
use SymPress\Orm\Metadata\EntityClassRegistry;
use SymPress\Orm\Metadata\MetadataFactory;
use SymPress\Orm\Tests\Fixtures\CachedAuthor;
use SymPress\Orm\Tests\Fixtures\Student;

/** The prefix changes the way switch_to_blog() and restore_current_blog() change it. */
final class MultisiteTest extends TestCase
{
    private \wpdb $database;

    private EntityManager $entityManager;

    protected function setUp(): void
    {
        $metadataFactory = new MetadataFactory();
        $this->database = new \wpdb();
        $this->entityManager = new EntityManager(
            $metadataFactory,
            new EntityClassRegistry($metadataFactory, classes: [CachedAuthor::class, Student::class]),
            new EntityHydrator(),
            $this->database,
            secondLevelCache: new ArrayCache(),
        );
    }

    public function testSitesDoNotShareEntitiesOrCacheEntries(): void
    {
        $main = $this->author('wp_', 'Main site');
        $second = $this->author('wp_2_', 'Second site');

        self::assertSame(['Main site', 'Second site'], [$main->name, $second->name]);
        self::assertSame($main, $this->author('wp_', 'Unread'));

        // The second-level cache answers now, and must also tell the sites apart.
        $this->entityManager->clear();
        self::assertSame('Main site', $this->author('wp_', 'Unread')->name);
        self::assertSame('Second site', $this->author('wp_2_', 'Unread')->name);
    }

    public function testFlushWritesOnlyEntitiesOfTheCurrentSite(): void
    {
        $author = $this->author('wp_', 'Main site');
        $author->name = 'Changed';

        $this->database->prefix = 'wp_2_';
        $this->entityManager->flush();
        self::assertSame([], $this->database->updated);

        $this->database->prefix = 'wp_';
        $this->entityManager->flush();
        self::assertCount(1, $this->database->updated);
        self::assertStringStartsWith('wp_', $this->database->updated[0]['table']);
        self::assertStringStartsNotWith('wp_2_', $this->database->updated[0]['table']);
    }

    public function testClearForgetsEntitiesOfEverySite(): void
    {
        $author = $this->author('wp_', 'Main site');

        $this->database->prefix = 'wp_2_';
        $this->entityManager->clear();
        $this->database->prefix = 'wp_';

        self::assertFalse($this->entityManager->contains($author));
    }

    public function testCollectionIsNotLoadedFromAnotherSite(): void
    {
        $this->database->resultRows = [['id' => '1', 'name' => 'Student']];
        $student = $this->entityManager->find(Student::class, 1);
        self::assertInstanceOf(Student::class, $student);

        $this->database->prefix = 'wp_2_';
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('another site');
        count($student->courses);
    }

    private function author(string $prefix, string $name): CachedAuthor
    {
        $this->database->prefix = $prefix;
        $this->database->resultRows = [['id' => 'author-1', 'name' => $name]];
        $author = $this->entityManager->find(CachedAuthor::class, 'author-1');
        self::assertInstanceOf(CachedAuthor::class, $author);

        return $author;
    }
}
