<?php

declare(strict_types=1);

namespace SirixTest\Mezzio\Scheduler\Storage;

use PHPUnit\Framework\TestCase;
use Sirix\Mezzio\Scheduler\SchedulerConfig;
use Sirix\Mezzio\Scheduler\Storage\FilesystemStorage;
use SirixTest\Mezzio\Scheduler\TemporaryDirectory;

final class FilesystemStorageTest extends TestCase
{
    use TemporaryDirectory;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = $this->temporaryPath('scheduler-storage');
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->dir);
    }

    public function testItCreatesTheStateDirectory(): void
    {
        $this->storage()->lockStore();

        self::assertDirectoryExists($this->dir);
    }

    public function testItDescribesItselfByDirectory(): void
    {
        self::assertSame($this->dir, (string) $this->storage());
    }

    public function testItSeparatesNamespacesInTheCache(): void
    {
        $this->storage()->cache('a')->get('k', static fn (): int => 1);

        self::assertTrue($this->storage()->cache('a')->hasItem('k'));
        self::assertFalse($this->storage()->cache('b')->hasItem('k'));
    }

    public function testItTellsWhetherANamespaceExistsWithoutCreatingIt(): void
    {
        self::assertFalse($this->storage()->hasNamespace('a'));
        self::assertDirectoryDoesNotExist($this->dir);

        $this->storage()->cache('a');

        self::assertTrue($this->storage()->hasNamespace('a'));
        self::assertFalse($this->storage()->hasNamespace('b'));
    }

    private function storage(): FilesystemStorage
    {
        return new FilesystemStorage(new SchedulerConfig([
            'scheduler' => [
                'state_dir' => $this->dir,
            ],
        ]));
    }
}
