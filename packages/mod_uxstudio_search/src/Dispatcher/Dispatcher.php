<?php

namespace Ux1\Module\UxStudioSearch\Site\Dispatcher;

use Joomla\CMS\Dispatcher\AbstractModuleDispatcher;
use Ux1\UxStudio\Core\Kernel;
use Ux1\UxStudio\Core\Lang;

\defined('_JEXEC') or die;

/**
 * Front-end module of the UX1 Studio "ai-search" module: a search field (header, sidebar) or the results block.
 */
class Dispatcher extends AbstractModuleDispatcher
{
    protected function getLayoutData(): array
    {
        $data         = parent::getLayoutData();
        $data['html'] = '';

        // UX1 Studio library missing or the module is switched off: render nothing.
        if (!class_exists(Kernel::class)) {
            return $data;
        }
        try {
            $registry = Kernel::instance()->registry();
            if (!$registry->isEnabled('ai-search') || !($module = $registry->module('ai-search'))) {
                return $data;
            }
            Lang::loadModule($this->app, 'ai-search', $module->path());
            $params = $data['params'];
            $atts   = [
                'design'      => (string) $params->get('design', ''),
                'layout'      => (string) $params->get('results_layout', ''),
                'placeholder' => (string) $params->get('placeholder', ''),
            ];
            $data['html'] = $params->get('display', 'field') === 'results' ? $module->results($atts) : $module->renderer()->field($atts);
        } catch (\Throwable $e) {
            \Joomla\CMS\Log\Log::add('mod_uxstudio_search: ' . $e->getMessage(), \Joomla\CMS\Log\Log::ERROR, 'uxstudio');
            $data['html'] = '';
        }

        return $data;
    }
}
