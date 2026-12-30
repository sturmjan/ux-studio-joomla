<?php

namespace Ux1\Module\UxStudioMap\Site\Dispatcher;

use Joomla\CMS\Dispatcher\AbstractModuleDispatcher;
use Ux1\UxStudio\Core\Kernel;
use Ux1\UxStudio\Core\Lang;
use Ux1\UxStudio\Core\ModuleContext;
use Ux1\UxStudio\Modules\Maps\Renderer;

\defined('_JEXEC') or die;

/**
 * Front-end module that shows one map of the UX1 Studio "maps" module (chosen in the module parameters).
 */
class Dispatcher extends AbstractModuleDispatcher
{
    protected function getLayoutData(): array
    {
        $data         = parent::getLayoutData();
        $data['html'] = '';

        // UX1 Studio library missing or the maps module is switched off: render nothing.
        if (!class_exists(Kernel::class)) {
            return $data;
        }
        $kernel   = Kernel::instance();
        $registry = $kernel->registry();
        if (!$registry->isEnabled('maps')) {
            return $data;
        }
        $module = $registry->module('maps');
        if (!$module) {
            return $data;
        }

        try {
            Lang::loadModule($this->app, 'maps', $module->path());
            $id           = (int) $data['params']->get('map_id', 0);
            $data['html'] = $id > 0 ? Renderer::render(new ModuleContext('maps', $this->app, $kernel), $id) : '';
        } catch (\Throwable $e) {
            \Joomla\CMS\Log\Log::add('mod_uxstudio_map: ' . $e->getMessage(), \Joomla\CMS\Log\Log::ERROR, 'uxstudio');
            $data['html'] = '';
        }

        return $data;
    }
}
