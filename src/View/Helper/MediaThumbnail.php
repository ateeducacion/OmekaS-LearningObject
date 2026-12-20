<?php
declare(strict_types=1);

namespace LearningObjectAdapter\View\Helper;

use Omeka\Api\Representation\MediaRepresentation;
use Omeka\View\Helper\Thumbnail;

/**
 * Core thumbnail helper that shows a default image for learning objects
 * without generated thumbnails.
 */
class MediaThumbnail extends Thumbnail
{
    private const DEFAULT_IMAGE = 'img/learning-object-thumb.png';

    public function __invoke($media, $type = 'medium', array $attribs = [])
    {
        if ($media instanceof MediaRepresentation
            && $media->ingester() === 'LearningObject'
            && !$media->hasThumbnails()
        ) {
            return $this->renderLearningObjectThumbnail($media, $attribs);
        }
        return parent::__invoke($media, $type, $attribs);
    }

    private function renderLearningObjectThumbnail(MediaRepresentation $media, array $attribs): string
    {
        $view = $this->getView();
        $attribs['src'] = $view->basePath() . '/modules/LearningObjectAdapter/asset/' . self::DEFAULT_IMAGE;
        $attribs['alt'] = $media->displayTitle();
        $attribs['class'] = isset($attribs['class'])
            ? $attribs['class'] . ' learning-object-thumbnail'
            : 'learning-object-thumbnail';
        return '<img ' . trim($this->htmlAttribs($attribs)) . '>';
    }
}
