<?php
declare(strict_types=1);

namespace LearningObjectAdapter\Media\Renderer;

use Interop\Container\ContainerInterface;
use Laminas\ServiceManager\Factory\FactoryInterface;
use LearningObjectAdapter\Service\ScormPackageManager;

class LearningObjectFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $container, $requestedName, ?array $options = null)
    {
        return new LearningObject($container->get(ScormPackageManager::class));
    }
}
