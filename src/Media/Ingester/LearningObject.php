<?php
declare(strict_types=1);

namespace LearningObjectAdapter\Media\Ingester;

use Laminas\Form\Element\File;
use Laminas\Form\Element\Hidden;
use Laminas\View\Renderer\PhpRenderer;
use LearningObjectAdapter\Service\ScormPackageManager;
use Omeka\Api\Request;
use Omeka\Entity\Media;
use Omeka\File\Downloader;
use Omeka\File\TempFile;
use Omeka\File\Uploader;
use Omeka\Media\Ingester\IngesterInterface;
use Omeka\Stdlib\ErrorStore;

/**
 * Ingest SCORM ZIP packages by upload or by URL.
 */
class LearningObject implements IngesterInterface
{
    private const MEDIA_TYPES = ['application/zip', 'application/x-zip-compressed', 'application/octet-stream'];

    public function __construct(
        private Uploader $uploader,
        private ScormPackageManager $scormPackageManager,
        private Downloader $downloader
    ) {
    }

    public function getLabel()
    {
        return 'Learning Object (Zip)'; // @translate
    }

    public function getDescription()
    {
        return 'Ingest a SCORM ZIP package by upload or URL.'; // @translate
    }

    public function getFileExtensions()
    {
        return ['zip'];
    }

    public function getRenderer()
    {
        return 'LearningObject';
    }

    public function getMediaTypes()
    {
        return self::MEDIA_TYPES;
    }

    public function ingest(Media $media, Request $request, ErrorStore $errorStore)
    {
        $data = $request->getContent();
        if (array_key_exists('ingest_url', $data)) {
            $this->ingestUrl($media, $request, $errorStore);
        } else {
            $this->ingestUpload($media, $request, $errorStore);
        }
    }

    private function ingestUrl(Media $media, Request $request, ErrorStore $errorStore): void
    {
        $data = $request->getContent();
        $url = $data['ingest_url'];
        if (array_key_exists('file_index', $data) || !$this->isAllowedUrl($url)) {
            $errorStore->addError(
                'ingest_url',
                'Provide an HTTP(S) URL without credentials or a file index.' // @translate
            );
            return;
        }

        // An explicit o:source names packages served from endpoints such as download.php?id=1.
        $source = $data['o:source'] ?? null;
        $filename = is_string($source) && $source !== ''
            ? basename($source)
            : basename(rawurldecode((string) parse_url($url, PHP_URL_PATH)));
        $filename = $filename ?: 'package.zip';
        if (!$this->acceptsFilename($filename, $errorStore)) {
            return;
        }

        $tempFile = $this->downloader->download($url, $errorStore);
        if (!$tempFile) {
            return;
        }
        $this->ingestTempFile($media, $request, $errorStore, $tempFile, $filename);
    }

    private function isAllowedUrl($url): bool
    {
        return is_string($url)
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)
            && parse_url($url, PHP_URL_USER) === null;
    }

    private function ingestUpload(Media $media, Request $request, ErrorStore $errorStore): void
    {
        $data = $request->getContent();
        $fileData = $request->getFileData();

        if (!isset($fileData['file'])) {
            $errorStore->addError('error', 'No files were uploaded'); // @translate
            return;
        }
        if (!isset($data['file_index'])) {
            $errorStore->addError('error', 'No file index was specified'); // @translate
            return;
        }
        $index = $data['file_index'];
        $file = $fileData['file'][$index] ?? null;
        if (!is_array($file) || !isset($file['name'], $file['tmp_name']) || !is_string($file['name'])) {
            $errorStore->addError('error', 'No file uploaded for the specified index'); // @translate
            return;
        }

        $filename = basename($file['name']);
        if (!$this->acceptsFilename($filename, $errorStore)
            || !$this->hasZipMediaType((string) $file['tmp_name'], $errorStore)
        ) {
            return;
        }
        $tempFile = $this->uploader->upload($file, $errorStore);
        if ($tempFile) {
            $this->ingestTempFile($media, $request, $errorStore, $tempFile, $filename);
        }
    }

    private function acceptsFilename(string $filename, ErrorStore $errorStore): bool
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (in_array($extension, ['elp', 'elpx'], true)) {
            $this->addMigrationAdvice($errorStore);
            return false;
        }
        return true;
    }

    private function addMigrationAdvice(ErrorStore $errorStore): void
    {
        $errorStore->addError(
            'elp',
            'Open this project in eXeLearning 4.x and export it as a SCORM ZIP before importing it.' // @translate
        );
    }

    /**
     * Detect eXeLearning projects renamed to .zip or served without an extension.
     */
    private function isExeProject(string $path): bool
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return false;
        }
        $isProject = $zip->locateName('imsmanifest.xml') === false
            && ($zip->locateName('content.xml') !== false || $zip->locateName('contentv3.xml') !== false);
        $zip->close();
        return $isProject;
    }

    private function hasZipMediaType(string $path, ErrorStore $errorStore): bool
    {
        $mediaType = is_file($path) ? (new \finfo(FILEINFO_MIME_TYPE))->file($path) : false;
        if (!in_array($mediaType, self::MEDIA_TYPES, true)) {
            $errorStore->addError('scorm', 'Only SCORM ZIP files are supported.'); // @translate
            return false;
        }
        return true;
    }

    /**
     * Validate, extract and store a package, deleting the temporary file and
     * any extracted copy whenever ingestion stops early.
     */
    private function ingestTempFile(
        Media $media,
        Request $request,
        ErrorStore $errorStore,
        TempFile $tempFile,
        string $filename
    ): void {
        $extractionDir = null;
        try {
            if (!$this->hasZipMediaType($tempFile->getTempPath(), $errorStore)) {
                return;
            }
            if (!$this->scormPackageManager->isValidScormPackage($tempFile, $errorStore)) {
                if ($this->isExeProject($tempFile->getTempPath())) {
                    $this->addMigrationAdvice($errorStore);
                }
                return;
            }

            $extractedPath = $this->scormPackageManager->extractScormPackage(
                $tempFile,
                $this->scormPackageManager->createExtractionDirectoryName(),
                $errorStore
            );
            if (!$extractedPath) {
                return;
            }
            // The manager may add a suffix when the name is taken: store the real one.
            $extractionDir = basename($extractedPath);

            $scormInfo = $this->scormPackageManager->getScormInfo($extractedPath);
            $media->setData([
                'learning_object' => true,
                'learning_object_data' => [
                    'type' => 'SCORM',
                    'extraction_path' => $extractionDir,
                    'scorm_info' => $scormInfo ?: [],
                ],
            ]);

            $tempFile->setSourceName($filename);
            if (!array_key_exists('o:source', $request->getContent())) {
                $media->setSource($filename);
            }
            $tempFile->mediaIngestFile($media, $request, $errorStore);
            if (!$errorStore->hasErrors()) {
                $extractionDir = null;
            }
        } finally {
            if ($extractionDir !== null) {
                $this->scormPackageManager->deleteExtractedPackage($extractionDir);
            }
            // Omeka deletes the file once stored, but validation can stop earlier.
            if (is_file($tempFile->getTempPath())) {
                $tempFile->delete();
            }
        }
    }

    public function form(PhpRenderer $view, array $options = [])
    {
        $infoTemplate = '
        <div class="media-file-info">
            <div class="media-file-thumbnail"></div>
            <div class="media-file-size"></div>
        </div>';

        $fileInput = new File('file[__index__]');
        $fileInput->setOptions([
            'label' => 'Learning Object Zip File', // @translate
            'info' => 'Upload a SCORM ZIP file.', // @translate
        ])->setAttributes([
            'required' => true,
            'accept' => '.zip',
            'class' => 'media-file-input',
            'data-info-template' => $infoTemplate,
        ]);

        $hiddenInput = new Hidden('o:media[__index__][file_index]');
        $hiddenInput->setValue('__index__')->setAttributes(['id' => 'hidden-field-__index__']);

        return $view->formRow($fileInput) . $view->formRow($hiddenInput);
    }
}
