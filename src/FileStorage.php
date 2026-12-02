<?php

namespace Pantono\Storage;

use Pantono\Storage\Repository\FileStorageRepository;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Pantono\Storage\Model\StoredFile;
use Pantono\Storage\Event\PreStoredFileSaveEvent;
use Pantono\Storage\Filter\StoredFileFilter;
use Pantono\Hydrator\Hydrator;
use Pantono\Storage\Event\PostStoredFileSaveEvent;
use League\Flysystem\Filesystem;
use Pantono\Contracts\Locator\UserInterface;
use League\Flysystem\Visibility;
use Symfony\Component\Console\Output\OutputInterface;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemException;
use Pantono\Storage\Helper\MimeTypeHelper;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Pantono\Storage\Exception\FileUploadError;
use Pantono\Storage\Model\StoredFileService;
use Pantono\Logger\Logger;
use Psr\Container\ContainerInterface;
use Pantono\Storage\Factory\FileSystemFactory;
use Pantono\Storage\Exception\NoFileServiceAvailable;
use Pantono\Storage\Model\UploadRules;

class FileStorage
{
    private FileStorageRepository $repository;
    private Hydrator $hydrator;
    private EventDispatcher $dispatcher;
    private Logger $logger;
    private ContainerInterface $container;

    public function __construct(
        FileStorageRepository $repository,
        Hydrator              $hydrator,
        EventDispatcher       $dispatcher,
        Logger                $logger,
        ContainerInterface    $container
    )
    {
        $this->repository = $repository;
        $this->hydrator = $hydrator;
        $this->dispatcher = $dispatcher;
        $this->logger = $logger;
        $this->container = $container;
    }

    public function uploadFileFromRequest(
        UploadedFile $uploadedFile,
        string $visibility = Visibility::PRIVATE,
        ?StoredFileService $service = null,
        ?UploadRules $rules = null,
        ?string $prefix = null
    ): StoredFile
    {
        if ($uploadedFile->getError()) {
            throw new FileUploadError($uploadedFile->getErrorMessage());
        }
        return $this->storeUpload($uploadedFile->getClientOriginalName(), $uploadedFile->getContent(), [
            'params' => [
                'ACL' => $visibility
            ]
        ], $service, $rules, $prefix);
    }

    /**
     * The uniqueSuffix argument is retained for compatibility; storage keys are always generated.
     * Supply a validated prefix separately instead of including folders in the filename.
     */
    public function uploadFile(
        string             $filename,
        string             $fileData,
        bool               $uniqueSuffix = true,
        string             $visibility = Visibility::PRIVATE,
        array              $additionalConfig = [],
        ?StoredFileService $service = null,
        ?UploadRules       $rules = null,
        ?string            $prefix = null
    ): StoredFile
    {
        $additionalConfig['params']['visibility'] = $visibility;
        return $this->storeUpload($filename, $fileData, $additionalConfig, $service, $rules, $prefix);
    }

    private function storeUpload(string $filename, string $fileData, array $config, ?StoredFileService $service, ?UploadRules $rules, ?string $prefix): StoredFile
    {
        if ($prefix !== null && !preg_match('~\A[a-z0-9_-]+(?:/[a-z0-9_-]+)*\z~D', $prefix)) {
            throw new FileUploadError('Invalid storage prefix');
        }
        $size = strlen($fileData);
        if ($rules?->maxBytes !== null && $size > $rules->maxBytes) {
            throw new FileUploadError('File exceeds the maximum upload size');
        }
        $mime = MimeTypeHelper::detectMimeType($fileData);
        if ($rules?->allowedMimeTypes !== null && ($mime === null || !in_array($mime, $rules->allowedMimeTypes, true))) {
            throw new FileUploadError('File type is not allowed');
        }

        $filename = basename(str_replace('\\', '/', preg_replace('/[\x00-\x1f\x7f]/', '', $filename)));
        $filename = trim($filename);
        $extension = pathinfo($filename, PATHINFO_EXTENSION);
        $extension = preg_match('/\A[a-zA-Z0-9]{1,10}\z/D', $extension) ? '.' . strtolower($extension) : '';
        $filename = substr($filename, 0, 255);
        while ($filename !== '' && !preg_match('//u', $filename)) {
            $filename = substr($filename, 0, -1);
        }
        $remoteFilename = ($prefix !== null ? $prefix . '/' : '') . bin2hex(random_bytes(16)) . $extension;
        $fileSystem = $this->getFilesystemForService($service);
        if ($fileSystem->fileExists($remoteFilename)) {
            throw new FileUploadError('A file with the generated storage key already exists');
        }
        $fileSystem->write($remoteFilename, $fileData, $config);
        $uri = $fileSystem->publicUrl($remoteFilename);
        $file = new StoredFile();
        $file->setOriginalFilename($filename);
        $file->setDateUploaded(new \DateTimeImmutable());
        $file->setFilename($remoteFilename);
        $file->setBucket('');
        $file->setStorageService($service ?? $this->getDefaultStorageService());
        $file->setFilesize($size);
        $file->setFileData($fileData);
        $file->setUri($uri);
        if ($mime) {
            $file->setMimeType($mime);
        }
        $this->saveFile($file);
        return $file;
    }

    public function hydrateFileData(StoredFile $file): void
    {
        $contents = $this->getFileData($file);
        if ($contents) {
            $file->setFileData($contents);
        }
    }

    public function getFileData(StoredFile $file): string
    {
        $fileSystem = $this->getFilesystemForService($file->getStorageService());
        return $fileSystem->read($file->getFilename());
    }

    public function openFileForUser(StoredFile $file, UserInterface $user, ?\DateTimeImmutable $expiryDate = null): string
    {
        $fileSystem = $this->getFilesystemForService($file->getStorageService());
        if ($expiryDate === null) {
            $expiryDate = new \DateTimeImmutable('+30 minute');
        }
        $uri = $fileSystem->temporaryUrl($file->getFilename(), $expiryDate);
        $this->repository->logFileAccess($file, $user->getId(), $uri, $expiryDate);
        return $uri;
    }

    public function getFileById(int $id): ?StoredFile
    {
        return $this->hydrator->hydrateCached('stored_file_' . $id, StoredFile::class, function () use ($id) {
            return $this->repository->getFileById($id);
        });
    }

    public function getFileByUri(string $uri): ?StoredFile
    {
        return $this->hydrator->hydrateCached('stored_file_uri_' . $uri, StoredFile::class, function () use ($uri) {
            return $this->repository->getFileByUri($uri);
        });
    }

    public function getFileByFilename(string $filename): ?StoredFile
    {
        return $this->hydrator->hydrate(StoredFile::class, $this->repository->getFileByFilename($filename));
    }

    /**
     * @return StoredFile[]
     */
    public function getFilesByFilter(StoredFileFilter $filter): array
    {
        return $this->hydrator->hydrateSet(StoredFile::class, $this->repository->getFilesByFilter($filter));
    }

    public function syncFiles(string $path = '/', ?OutputInterface $output = null, ?StoredFileService $service = null): void
    {
        $service = $service ?? $this->getDefaultStorageService();
        $fileSystem = $this->getFilesystemForService($service);
        $listing = $fileSystem->listContents($path);
        foreach ($listing->getIterator() as $file) {
            /**
             * @var FileAttributes $file
             */
            if ($file->isFile()) {
                $localFile = $this->getFileByFilename($file->path());
                if (!$localFile) {
                    $newFile = new StoredFile();
                    $newFile->setFilename($file->path());
                    $newFile->setFilesize($file->fileSize());
                    $newFile->setOriginalFilename($file->path());
                    $newFile->setStorageService($service);
                    $visibility = $file->visibility();
                    if ($visibility) {
                        $newFile->setAcl($visibility);
                    }
                    $mime = MimeTypeHelper::guessMimeType($file->path());
                    if ($mime) {
                        $newFile->setMimeType($mime);
                    }
                    try {
                        $newFile->setUri($fileSystem->publicUrl($file->path()));
                    } catch (FilesystemException $e) {
                        continue;
                    }
                    $uploaded = new \DateTimeImmutable();
                    $mod = $file->lastModified();
                    if ($mod) {
                        $uploaded = \DateTimeImmutable::createFromFormat('U', (string)$mod);
                        if (!$uploaded) {
                            $uploaded = new \DateTimeImmutable();
                        }
                    }
                    $newFile->setDateUploaded($uploaded);
                    $extraData = $file->extraMetadata();
                    if (isset($extraData['ETag'])) {
                        $newFile->setEtag($extraData['ETag']);
                    }
                    $this->saveFile($newFile);
                    if ($output) {
                        $output->writeln('[' . date('d/m/Y H:i:s') . '] File ' . $file->path() . ' has been uploaded');
                    }
                }
            } elseif ($file->type() === 'dir' && $file->path() !== '.' && $file->path() !== '..') {
                $this->syncFiles($file->path(), $output);
            }
        }
    }


    public function saveFile(StoredFile $file): void
    {
        $previous = null;
        if ($file->getId()) {
            $previous = $this->getFileById($file->getId());
        }
        $event = new PreStoredFileSaveEvent();
        $event->setCurrent($file);
        $event->setPrevious($previous);
        $this->dispatcher->dispatch($event);

        $this->repository->saveFile($file);

        $event = new PostStoredFileSaveEvent();
        $event->setCurrent($file);
        $event->setPrevious($previous);
        $this->dispatcher->dispatch($event);
    }

    public function getFilesystemForService(?StoredFileService $service = null): ?Filesystem
    {
        if (!$service) {
            $service = $this->getDefaultStorageService();
        }
        if (!$service) {
            throw new NoFileServiceAvailable('No file service has been configured');
        }
        $key = 'file_storage_service_' . $service->getId();
        if ($this->container->has($key)) {
            return $this->container->get($key);
        }
        $factory = new FileSystemFactory($service->getInterpolatedDsn(), $this->logger, $service->getAdapterOptions(), $service->getOptions());
        $this->container[$key] = $factory->createInstance();

        return $this->container[$key];
    }

    public function getServiceById(int $id): ?StoredFileService
    {
        return $this->hydrator->lookupRecord(StoredFileService::class, $id);
    }

    public function getDefaultStorageService(): ?StoredFileService
    {
        return $this->hydrator->hydrate(StoredFileService::class, $this->repository->getDefaultStorageService());
    }
}
