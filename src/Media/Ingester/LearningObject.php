<?php
namespace LearningObjectAdapter\Media\Ingester;

use Omeka\Media\Ingester\IngesterInterface;
use Omeka\File\Downloader;
use Omeka\File\TempFile;
use Omeka\File\Uploader;
use Omeka\Api\Manager;
use Omeka\Job\Dispatcher;
use Omeka\Entity\Media;
use Laminas\Form\Element\File;
use Laminas\Form\Element\Hidden;
use Omeka\Api\Request;
use Omeka\Stdlib\ErrorStore;
use Laminas\View\Renderer\PhpRenderer;
use Laminas\Form\Element\Text;
use LearningObjectAdapter\Service\ScormPackageManager;

class LearningObject implements IngesterInterface
{
    /**
     * @var uploader
     */
    protected $uploader;

    /**
     * @var ScormPackageManager
     */
    protected $ScormPackageManager;

    /**
     * @var ApiManager
     */
    protected $apiManager;

    /**
     * @var Dispatcher
     */
    protected $dispatcher;

    /**
     * Constructor.
     *
     * @param uploader $uploader
     * @param ApiManager $apiManager
     * @param Dispatcher $dispatcher
     */
    public function __construct(
        Uploader $uploader,
        Manager $apiManager,
        Dispatcher $dispatcher,
        ScormPackageManager $ScormPackageManager,
        private Downloader $downloader
    ) {
        $this->uploader = $uploader;
        $this->apiManager = $apiManager;
        $this->dispatcher = $dispatcher;
        $this->ScormPackageManager=$ScormPackageManager;
    }

    /**
     * Get the ingester's label.
     *
     * @return string
     */
    public function getLabel()
    {
        return 'Learning Object (Zip)'; // @translate
    }

    /**
     * Get the ingester's description.
     *
     * @return string
     */
    public function getDescription()
    {
        return 'Ingest a SCORM ZIP package by upload or URL.'; // @translate
    }

    /**
     * Get the ingester's allowed file extensions.
     *
     * @return array
     */
    public function getFileExtensions()
    {
        return ['zip'];
    }
    /**
     * Get the ingester's allowed media types.
     *
     * @return array
     */
    public function getRenderer()
    {
        return 'LearningObject';
    }
    /**
     * Get the ingester's allowed media types.
     *
     * @return array
     */
    public function getMediaTypes()
    {
        return ['application/zip', 'application/x-zip-compressed', 'application/octet-stream'];
    }

    /**
     * Ingest media from the given data.
     *
     * @param Media $media
     * @param Request $request
     * @param ErrorStore $errorStore
     * @return void
     */
    public function ingest(Media $media, Request $request, ErrorStore $errorStore)
    {
        $data = $request->getContent();
        if (array_key_exists('ingest_url', $data)) {
            $url = $data['ingest_url'];
            if (array_key_exists('file_index', $data)
                || !is_string($url)
                || !filter_var($url, FILTER_VALIDATE_URL)
                || !in_array(strtolower(parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)
                || parse_url($url, PHP_URL_USER) !== null
            ) {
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
            try {
                $this->validateMediaType($tempFile->getTempPath());
                $this->ingestPackage($media, $request, $errorStore, $tempFile, $filename);
            } finally {
                // Omeka deletes the file on storage, but validation can exit earlier.
                if (is_file($tempFile->getTempPath())) {
                    $tempFile->delete();
                }
            }
            return;
        }

        $fileData = $request->getFileData();

        if (!isset($fileData['file'])) {
            $errorStore->addError('error', 'No files were uploaded');
            return;
        }

        if (!isset($data['file_index'])) {
            $errorStore->addError('error', 'No file index was specified');
            return;
        }

        $index = $data['file_index'];
        if (!isset($fileData['file'][$index])) {
            $errorStore->addError('error', 'No file uploaded for the specified index');
            return;
        }

        $file = $fileData['file'][$index];
        if (!$this->acceptsFilename($file['name'], $errorStore)) {
            return;
        }
        $this->validateMediaType($file['tmp_name']);
        $tempFile = $this->uploader->upload($file, $errorStore);
        if ($tempFile) {
            $this->ingestPackage($media, $request, $errorStore, $tempFile, $file['name']);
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

    private function validateMediaType(string $path): void
    {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        if (!in_array($finfo->file($path), $this->getMediaTypes(), true)) {
            throw new \Omeka\Api\Exception\ValidationException('Only SCORM ZIP files are supported.'); // @translate
        }
    }

    private function ingestPackage(
        Media $media,
        Request $request,
        ErrorStore $errorStore,
        TempFile $tempFile,
        string $filename
    ): void {
        $data = $request->getContent();
        if (!$this->ScormPackageManager->isValidScormPackage($tempFile, $errorStore)) {
            if ($this->isExeProject($tempFile->getTempPath())) {
                $this->addMigrationAdvice($errorStore);
            }
            return;
        }

        $extractionDir = 'scorm_' . uniqid();
        $extractedPath = $this->ScormPackageManager->extractScormPackage($tempFile, $extractionDir, $errorStore);
        if (!$extractedPath) {
            return;
        }

        $scormInfo = $this->ScormPackageManager->getScormInfo($extractedPath);
        $media->setData([
            'learning_object' => true,
            'learning_object_data' => [
                'type' => 'SCORM',
                'extraction_path' => $extractionDir,
                'scorm_info' => $scormInfo ?: [],
            ],
        ]);

        $tempFile->setSourceName($filename);
        if (!array_key_exists('o:source', $data)) {
            $media->setSource($filename);
        }

        $tempFile->mediaIngestFile($media, $request, $errorStore);
    }

    /**
     * Get the form element for the ingester.
     *
     * @return
     */
    public function form(PhpRenderer $view, array $options = [])
    {
        $infoTemplate = '
        <div class="media-file-info">
            <div class="media-file-thumbnail"></div>
            <div class="media-file-size">
        </div>';

        $fileInput = new File('file[__index__]');
        $fileInput->setOptions([
            'label' => 'Learning Object Zip File', // @translate
            'info' => 'Upload a SCORM ZIP file.', // @translate
        ])
        ->setAttributes([
            'enctype' => 'multipart/form-data',
            'required' => true,
            'accept' => '.zip',
            'class' => 'media-file-input',
            'data-info-template' => $infoTemplate,
            
        ]);

        // Create the hidden input
        $hiddenInput = new Hidden('o:media[__index__][file_index]');
        $hiddenInput->setValue('__index__')
        ->setAttributes([
            'id' => 'hidden-field-__index__'
        ]);
        
        return  $view->formRow($fileInput) .
                $view->formRow($hiddenInput);
    }
}
