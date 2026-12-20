<?php
declare(strict_types=1);

namespace LearningObjectAdapter\Media\Renderer;

use Laminas\View\Renderer\PhpRenderer;
use LearningObjectAdapter\Service\ScormPackageManager;
use Omeka\Api\Representation\MediaRepresentation;
use Omeka\Media\Renderer\RendererInterface;

/**
 * Render a learning object as a card with launch and download links.
 */
class LearningObject implements RendererInterface
{
    /** Package types stored by this and earlier releases. */
    private const PACKAGE_TYPES = ['SCORM', 'eXeLearning'];

    public function __construct(private ScormPackageManager $scormPackageManager)
    {
    }

    public function render(PhpRenderer $view, MediaRepresentation $media, array $options = [])
    {
        $view->headLink()->appendStylesheet($view->assetUrl('css/learning-object.css', 'LearningObjectAdapter'));

        $data = $media->mediaData();
        $learningObjectData = is_array($data['learning_object_data'] ?? null) ? $data['learning_object_data'] : [];
        if (!in_array($learningObjectData['type'] ?? null, self::PACKAGE_TYPES, true)) {
            return '<div class="learning-object-container"><p class="learning-object-empty">'
                . $view->escapeHtml($view->translate('No learning object data available.'))
                . '</p></div>';
        }

        $scormInfo = is_array($learningObjectData['scorm_info'] ?? null) ? $learningObjectData['scorm_info'] : [];
        $launchUrl = $this->scormPackageManager->getLaunchUri(
            (string) ($learningObjectData['extraction_path'] ?? ''),
            (string) ($scormInfo['entry_point'] ?? '')
        );

        return '<div class="learning-object-container">'
            . $view->partial('common/scorm-package', [
                'media' => $media,
                'scormInfo' => $scormInfo,
                'launchUrl' => $launchUrl,
                'options' => $options,
            ])
            . '</div>';
    }
}
