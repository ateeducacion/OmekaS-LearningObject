<?php
declare(strict_types=1);

namespace LearningObjectAdapter\Service\ViewHelper;

use Interop\Container\ContainerInterface;
use Laminas\ServiceManager\Factory\FactoryInterface;
use LearningObjectAdapter\View\Helper\MediaThumbnail;

class MediaThumbnailFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, ?array $options = null)
    {
        return new MediaThumbnail();
    }
}
