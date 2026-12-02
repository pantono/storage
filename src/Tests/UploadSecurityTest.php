<?php

namespace Pantono\Storage\Tests;

use League\Flysystem\Filesystem;
use League\Flysystem\Visibility;
use Pantono\Storage\Exception\FileUploadError;
use Pantono\Storage\FileStorage;
use Pantono\Storage\Model\StoredFileService;
use Pantono\Storage\Model\UploadRules;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class UploadSecurityTest extends TestCase
{
    private function storage(Filesystem $filesystem): FileStorage
    {
        $storage = $this->getMockBuilder(FileStorage::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getFilesystemForService', 'saveFile'])
            ->getMock();
        $storage->method('getFilesystemForService')->willReturn($filesystem);
        return $storage;
    }

    private function filesystem(): Filesystem&MockObject
    {
        $filesystem = $this->createMock(Filesystem::class);
        $filesystem->method('publicUrl')->willReturnCallback(fn (string $key): string => 'https://storage.example/' . $key);
        return $filesystem;
    }

    private function uploadedFile(string $name, string $content, int $error = UPLOAD_ERR_OK): UploadedFile
    {
        $file = $this->getMockBuilder(UploadedFile::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getClientOriginalName', 'getClientMimeType', 'getContent', 'getError', 'getErrorMessage'])
            ->getMock();
        $file->method('getClientOriginalName')->willReturn($name);
        $file->method('getClientMimeType')->willReturn('application/pdf');
        $file->method('getContent')->willReturn($content);
        $file->method('getError')->willReturn($error);
        $file->method('getErrorMessage')->willReturn('Upload failed');
        return $file;
    }

    public function testGeneratedKeysAreDistinctAndClientNameIsOnlyMetadata(): void
    {
        $filesystem = $this->filesystem();
        $keys = [];
        $filesystem->expects($this->exactly(2))->method('write')->willReturnCallback(
            function (string $key, string $data) use (&$keys): void {
                $keys[] = $key;
                $this->assertSame('hello', $data);
            }
        );
        $storage = $this->storage($filesystem);
        $service = new StoredFileService();
        $first = $storage->uploadFile("../../private/na\x01me.txt", 'hello', false, Visibility::PRIVATE, [], $service);
        $second = $storage->uploadFile("../../private/na\x01me.txt", 'hello', false, Visibility::PRIVATE, [], $service);

        $this->assertCount(2, $keys);
        $this->assertNotSame($keys[0], $keys[1]);
        foreach ([$first, $second] as $index => $file) {
            $this->assertSame($keys[$index], $file->getFilename());
            $this->assertMatchesRegularExpression('/^[a-zA-Z0-9_-]+\.txt$/D', $file->getFilename());
            $this->assertGreaterThanOrEqual(20, strlen(pathinfo($file->getFilename(), PATHINFO_FILENAME)));
            $this->assertStringNotContainsString('name', $file->getFilename());
            $this->assertSame('name.txt', $file->getOriginalFilename());
        }
    }

    public function testExtensionlessAndUnsafeExtensionsDoNotCreateUnsafeKeys(): void
    {
        $storage = $this->storage($this->filesystem());
        $service = new StoredFileService();
        foreach (['README', 'file.bad!extension'] as $name) {
            $file = $storage->uploadFile($name, 'hello', true, Visibility::PRIVATE, [], $service);
            $this->assertMatchesRegularExpression('/^[a-zA-Z0-9_-]+(?:\.[a-zA-Z0-9]+)?$/D', $file->getFilename());
            $this->assertFalse(str_ends_with($file->getFilename(), '.'));
            if ($name === 'README') {
                $this->assertStringNotContainsString('.', $file->getFilename());
            }
        }
    }

    public function testOriginalNameIsBoundedAndStrippedOfControlCharacters(): void
    {
        $storage = $this->storage($this->filesystem());
        $file = $storage->uploadFile('dir/' . str_repeat('a', 500) . "\n.txt", 'hello', true, Visibility::PRIVATE, [], new StoredFileService());
        $this->assertLessThanOrEqual(255, strlen($file->getOriginalFilename()));
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x1f\x7f\/\\\\]/', $file->getOriginalFilename());
    }

    public function testValidPrefixIsSeparateFromClientFilename(): void
    {
        $storage = $this->storage($this->filesystem());
        $file = $storage->uploadFile('../report.pdf', 'hello', true, Visibility::PRIVATE, [], new StoredFileService(), null, 'identity-documents/user_1');
        $this->assertMatchesRegularExpression('~^identity-documents/user_1/[a-zA-Z0-9_-]+\.pdf$~D', $file->getFilename());
    }

    public static function invalidPrefixes(): array
    {
        return [['../outside'], ['/absolute'], ['folder/../other'], ['folder//child'], ['folder/'], ['Uppercase'], ['folder\\child'], ["folder\nchild"]];
    }

    /** @dataProvider invalidPrefixes */
    public function testInvalidPrefixesAreRejectedBeforeWriting(string $prefix): void
    {
        $filesystem = $this->filesystem();
        $filesystem->expects($this->never())->method('write');
        $storage = $this->storage($filesystem);
        try {
            $storage->uploadFile('report.txt', 'hello', true, Visibility::PRIVATE, [], new StoredFileService(), null, $prefix);
        } catch (\InvalidArgumentException|FileUploadError $e) {
            return;
        }
        $this->fail('Invalid prefix was accepted');
    }

    public function testRequestUsesGeneratedKeyAndContentMetadata(): void
    {
        $filesystem = $this->filesystem();
        $filesystem->expects($this->once())->method('write')->with($this->stringStartsWith('incoming/'), "héllo");
        $storage = $this->storage($filesystem);
        $file = $storage->uploadFileFromRequest($this->uploadedFile('../report.pdf', "héllo"), Visibility::PRIVATE, new StoredFileService(), new UploadRules(['text/plain'], 6), 'incoming');
        $this->assertMatchesRegularExpression('~^incoming/[a-zA-Z0-9_-]+\.pdf$~D', $file->getFilename());
        $this->assertSame('report.pdf', $file->getOriginalFilename());
        $this->assertSame('text/plain', $file->getMimeType());
        $this->assertSame(6, $file->getFilesize());
    }

    public function testRequestUploadErrorIsRejectedBeforeWriting(): void
    {
        $filesystem = $this->filesystem();
        $filesystem->expects($this->never())->method('write');
        $storage = $this->storage($filesystem);
        $this->expectException(FileUploadError::class);
        $storage->uploadFileFromRequest($this->uploadedFile('a.txt', 'hello', UPLOAD_ERR_PARTIAL), Visibility::PRIVATE, new StoredFileService());
    }

    public function testRequestRejectsInvalidPrefixBeforeWriting(): void
    {
        $filesystem = $this->filesystem();
        $filesystem->expects($this->never())->method('write');
        $storage = $this->storage($filesystem);
        try {
            $storage->uploadFileFromRequest($this->uploadedFile('a.txt', 'hello'), Visibility::PRIVATE, new StoredFileService(), null, '../outside');
        } catch (\InvalidArgumentException|FileUploadError $e) {
            return;
        }
        $this->fail('Invalid request prefix was accepted');
    }

    public function testContentMimeAndByteSizeAreStoredForStringUploads(): void
    {
        $storage = $this->storage($this->filesystem());
        $file = $storage->uploadFile('misleading.pdf', "héllo", true, Visibility::PRIVATE, [], new StoredFileService(), new UploadRules(['text/plain'], 6));
        $this->assertSame('text/plain', $file->getMimeType());
        $this->assertSame(6, $file->getFilesize());
    }

    /** @dataProvider rejectedRules */
    public function testRulesRejectBothUploadPathsBeforeWriting(?array $allowed, ?int $maxBytes): void
    {
        $filesystem = $this->filesystem();
        $filesystem->expects($this->never())->method('write');
        $storage = $this->storage($filesystem);
        $storage->expects($this->never())->method('saveFile');
        $rules = new UploadRules($allowed, $maxBytes);
        $service = new StoredFileService();
        foreach ([false, true] as $request) {
            try {
                if ($request) {
                    $storage->uploadFileFromRequest($this->uploadedFile('spoofed.pdf', "héllo"), Visibility::PRIVATE, $service, $rules);
                } else {
                    $storage->uploadFile('spoofed.pdf', "héllo", true, Visibility::PRIVATE, [], $service, $rules);
                }
                $this->fail('Upload rules did not reject the content');
            } catch (FileUploadError $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public static function rejectedRules(): array
    {
        return [[['application/pdf'], null], [null, 5]];
    }

    public function testCollisionIsCheckedAndNeverOverwritten(): void
    {
        $filesystem = $this->filesystem();
        $checked = [];
        $filesystem->expects($this->atLeastOnce())->method('fileExists')->willReturnCallback(
            function (string $key) use (&$checked): bool {
                $checked[] = $key;
                return count($checked) === 1;
            }
        );
        $filesystem->method('write')->willReturnCallback(function (string $key) use (&$checked): void {
            $this->assertContains($key, $checked);
            $this->assertNotSame($checked[0], $key, 'A pre-existing key must never be overwritten');
        });
        try {
            $this->storage($filesystem)->uploadFile('report.txt', 'hello', true, Visibility::PRIVATE, [], new StoredFileService());
        } catch (FileUploadError $e) {
            $this->assertNotEmpty($checked);
        }
    }
}
