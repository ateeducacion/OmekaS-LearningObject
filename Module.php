<?php
declare(strict_types=1);

namespace LearningObjectAdapter;

use Laminas\EventManager\Event;
use Laminas\EventManager\SharedEventManagerInterface;
use Laminas\Mvc\Controller\AbstractController;
use Laminas\ServiceManager\ServiceLocatorInterface;
use Laminas\View\Renderer\PhpRenderer;
use LearningObjectAdapter\Form\ConfigForm;
use LearningObjectAdapter\Service\ScormPackageManager;
use Omeka\Module\AbstractModule;
use Omeka\Mvc\Controller\Plugin\Messenger;
use Omeka\Stdlib\Message;

/**
 * Main class for the Learning Object Adapter module.
 */
class Module extends AbstractModule
{
    public function getConfig()
    {
        return include __DIR__ . '/config/module.config.php';
    }

    public function install(ServiceLocatorInterface $serviceLocator)
    {
        $messenger = new Messenger();
        $messenger->addSuccess(new Message('Learning Object Adapter module installed.')); // @translate
    }

    public function uninstall(ServiceLocatorInterface $serviceLocator)
    {
        $messenger = new Messenger();
        $messenger->addWarning(new Message('Learning Object Adapter module uninstalled.')); // @translate
    }

    public function attachListeners(SharedEventManagerInterface $sharedEventManager): void
    {
        // Entity events also fire when media are removed with their item or in
        // batch deletions, which do not go through the media API adapter.
        $sharedEventManager->attach(
            'Omeka\Entity\Media',
            'entity.remove.post',
            [$this, 'handleMediaDeletion']
        );
    }

    /**
     * Delete the extracted package of a removed learning object media.
     */
    public function handleMediaDeletion(Event $event): void
    {
        $media = $event->getTarget();
        if (!is_object($media) || !method_exists($media, 'getData')) {
            return;
        }
        $mediaData = $media->getData();
        if (!is_array($mediaData) || empty($mediaData['learning_object'])) {
            return;
        }
        $extractionPath = $mediaData['learning_object_data']['extraction_path'] ?? null;
        if (!is_string($extractionPath) || $extractionPath === '') {
            return;
        }

        $this->getServiceLocator()
            ->get(ScormPackageManager::class)
            ->deleteExtractedPackage($extractionPath);
    }

    /**
     * Get the configuration form for this module.
     *
     * @param PhpRenderer $renderer
     * @return string
     */
    public function getConfigForm(PhpRenderer $renderer)
    {
        $settings = $this->getServiceLocator()->get('Omeka\Settings');

        $form = new ConfigForm();
        $form->init();

        $form->setData([
            'activate_LearningObjectAdapter_cb' => $settings->get('activate_LearningObjectAdapter', 1),
        ]);
        
        return $renderer->formCollection($form, false);
    }
    
    /**
     * Handle the configuration form submission.
     *
     * @param AbstractController $controller
     */
    public function handleConfigForm(AbstractController $controller)
    {
        $settings = $this->getServiceLocator()->get('Omeka\Settings');
        $post = $controller->params()->fromPost();
        $value = ($post['activate_LearningObjectAdapter_cb'] ?? '0') === '1' ? 1 : 0;
        $settings->set('activate_LearningObjectAdapter', $value);
    }
}
