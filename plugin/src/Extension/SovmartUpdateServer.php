<?php

declare(strict_types=1);

namespace Joomla\Plugin\System\SovmartUpdateServer\Extension;

defined('_JEXEC') or die;

use Joomla\Application\ApplicationEvents;
use Joomla\CMS\Event\Model\AfterChangeStateEvent;
use Joomla\CMS\Event\Model\AfterSaveEvent;
use Joomla\CMS\Event\Model\BeforeChangeStateEvent;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Event\EventInterface;
use Joomla\Event\SubscriberInterface;
use Joomla\Plugin\System\SovmartUpdateServer\Service\UpdateServerConfigurationService;
use Joomla\Plugin\System\SovmartUpdateServer\Service\UpdateServerManagerService;

final class SovmartUpdateServer extends CMSPlugin implements SubscriberInterface
{
    protected $autoloadLanguage = true;

    public function __construct(
        $subject,
        array $config,
        private readonly UpdateServerManagerService $manager,
        private readonly UpdateServerConfigurationService $configuration
    ) {
        parent::__construct($subject, $config);
    }

    public static function getSubscribedEvents(): array
    {
        return [
            ApplicationEvents::BEFORE_EXECUTE => 'configureJoomlaUpdateServer',
            'onBeforeExecute'                 => 'configureJoomlaUpdateServer',
            ApplicationEvents::AFTER_EXECUTE  => 'restoreAfterExecute',
            'onBeforeRespond'                  => 'restoreAfterExecute',
            'onExtensionChangeState'          => 'onExtensionChangeState',
            'onContentChangeState'            => 'onContentChangeState',
            'onExtensionAfterSave'             => 'onExtensionAfterSave',
        ];
    }

    public function restoreAfterExecute(EventInterface $event): void
    {
        if ($this->manager->isManagedPluginDisabled()) {
            $this->restorePreviousUpdateServer();
        }
    }

    public function onExtensionChangeState(BeforeChangeStateEvent $event): void
    {
        if ($event->getContext() === 'com_installer.manage') {
            $this->restoreWhenDisabled($event->getPks(), $event->getValue());
        }
    }

    public function onContentChangeState(AfterChangeStateEvent $event): void
    {
        if ($event->getContext() === 'com_plugins.plugin') {
            $this->restoreWhenDisabled($event->getPks(), $event->getValue());
        }
    }

    public function onExtensionAfterSave(AfterSaveEvent $event): void
    {
        if ($event->getIsNew()) {
            return;
        }

        $item = $event->getItem();

        if (
            $event->getContext() === 'com_config.component'
            && (string) ($item->element ?? '') === 'com_joomlaupdate'
        ) {
            $this->handleUpdateServerSelection();

            return;
        }

        if ($event->getContext() !== 'com_plugins.plugin') {
            return;
        }

        if ((int) ($item->enabled ?? 1) === 0) {
            $this->restoreWhenDisabled([(int) ($item->extension_id ?? 0)], 0);
        }
    }

    private function restoreWhenDisabled(array $extensionIds, int $state): void
    {
        if ($state !== 0 || !$this->manager->isManagedPluginAmong($extensionIds)) {
            return;
        }

        $this->restorePreviousUpdateServer();
    }

    private function restorePreviousUpdateServer(): void
    {
        if ((int) $this->params->get('_resume_on_enable', 0) === 1) {
            return;
        }

        try {
            if ((int) $this->params->get('_manual_override', 0) === 1) {
                $this->params->set('_manual_override', 0);
                $this->params->set('_manual_override_location', '');
                $this->params->set('_resume_on_enable', 1);
                $this->manager->savePluginParams($this->params);

                return;
            }

            if (!$this->manager->restore($this->params)) {
                throw new \RuntimeException('The Joomla core update site has changed outside the SovMart plugin.');
            }

            $this->params->set('_resume_on_enable', 1);
            $this->manager->savePluginParams($this->params);
        } catch (\Throwable $exception) {
            Log::add(
                'Unable to restore the previous Joomla update server: ' . $exception->getMessage(),
                Log::ERROR,
                'plg_system_sovmartupdateserver'
            );
            $this->getApplication()->enqueueMessage(
                Text::sprintf('PLG_SYSTEM_SOVMARTUPDATESERVER_RESTORE_ERROR', $exception->getMessage()),
                'warning'
            );
        }
    }

    public function configureJoomlaUpdateServer(EventInterface $event): void
    {
        $application = $this->getApplication();

        if (!$application->isClient('administrator') && !$application->isClient('cli')) {
            return;
        }

        if ((int) $this->params->get('_resume_on_enable', 0) === 1) {
            try {
                $location = $this->manager->apply(
                    $this->configuration->getRepositoryUrl(),
                    $this->configuration->getTrustedRoot(),
                    (string) $this->params->get('_managed_location', '')
                );
                $this->params->set('_managed_location', $location);
                $this->params->set('_manual_override', 0);
                $this->params->set('_manual_override_location', '');
                $this->params->set('_resume_on_enable', 0);
                $this->manager->savePluginParams($this->params);
            } catch (\Throwable $exception) {
                Log::add(
                    'Unable to resume the SovMart TUF update server: ' . $exception->getMessage(),
                    Log::ERROR,
                    'plg_system_sovmartupdateserver'
                );

                if ($application->isClient('administrator')) {
                    $application->enqueueMessage(
                        Text::sprintf('PLG_SYSTEM_SOVMARTUPDATESERVER_CONFIG_ERROR', $exception->getMessage()),
                        'error'
                    );
                }
            }

            return;
        }

        if ((int) $this->params->get('_manual_override', 0) === 1) {
            if (
                $this->manager->getSelectedUpdateServerLocation()
                !== (string) $this->params->get('_manual_override_location', '')
            ) {
                $this->handleUpdateServerSelection();
            }

            return;
        }

        $managedLocation = (string) $this->params->get('_managed_location', '');

        if ($managedLocation !== '' && $this->manager->hasManualUpdateServerSelection($managedLocation)) {
            $this->handleUpdateServerSelection();

            return;
        }

        try {
            $location = $this->manager->apply(
                $this->configuration->getRepositoryUrl(),
                $this->configuration->getTrustedRoot(),
                (string) $this->params->get('_managed_location', '')
            );

            if ((string) $this->params->get('_managed_location', '') !== $location) {
                $this->params->set('_managed_location', $location);
                $this->manager->savePluginParams($this->params);
            }
        } catch (\Throwable $exception) {
            Log::add(
                'Unable to configure the SovMart TUF update server: ' . $exception->getMessage(),
                Log::ERROR,
                'plg_system_sovmartupdateserver'
            );

            if ($application->isClient('administrator')) {
                $application->enqueueMessage(
                    Text::sprintf(
                        'PLG_SYSTEM_SOVMARTUPDATESERVER_CONFIG_ERROR',
                        $exception->getMessage()
                    ),
                    'error'
                );
            }
        }
    }

    private function handleUpdateServerSelection(): void
    {
        try {
            $location = $this->configuration->getRepositoryUrl();

            if (!$this->manager->hasManualUpdateServerSelection($location)) {
                $this->params->set('_manual_override', 0);
                $this->params->set('_manual_override_location', '');
                $this->manager->savePluginParams($this->params);
                $this->manager->apply(
                    $location,
                    $this->configuration->getTrustedRoot(),
                    (string) $this->params->get('_managed_location', '')
                );

                return;
            }

            if (
                (int) $this->params->get('_manual_override', 0) === 1
                && $this->manager->getSelectedUpdateServerLocation()
                    === (string) $this->params->get('_manual_override_location', '')
            ) {
                return;
            }

            $warning = $this->manager->releaseToSelectedServer($this->params);
            $this->params->set('_manual_override', 1);
            $this->params->set('_manual_override_location', $this->manager->getSelectedUpdateServerLocation());
            $this->manager->savePluginParams($this->params);

            if ($warning !== null) {
                $this->getApplication()->enqueueMessage(
                    Text::_('PLG_SYSTEM_SOVMARTUPDATESERVER_TUF_ROOT_REQUIRED'),
                    'warning'
                );
            }
        } catch (\Throwable $exception) {
            Log::add(
                'Unable to release the Joomla update server: ' . $exception->getMessage(),
                Log::ERROR,
                'plg_system_sovmartupdateserver'
            );
            $this->getApplication()->enqueueMessage(
                Text::sprintf('PLG_SYSTEM_SOVMARTUPDATESERVER_CONFIG_ERROR', $exception->getMessage()),
                'error'
            );
        }
    }
}
