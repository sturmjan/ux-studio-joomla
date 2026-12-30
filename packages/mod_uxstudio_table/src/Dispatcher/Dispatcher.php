<?php

namespace Ux1\Module\UxStudioTable\Site\Dispatcher;

use Joomla\CMS\Dispatcher\AbstractModuleDispatcher;
use Ux1\UxStudio\Core\Kernel;
use Ux1\UxStudio\Core\Lang;
use Ux1\UxStudio\Core\ModuleContext;
use Ux1\UxStudio\Modules\Tables\Renderer;

\defined('_JEXEC') or die;

/**
 * Front-end module that shows one table of the UX1 Studio "tables" module (chosen in the module parameters).
 */
class Dispatcher extends AbstractModuleDispatcher
{
    protected function getLayoutData(): array
    {
        $data         = parent::getLayoutData();
        $data['html'] = '';

        // UX1 Studio library missing or the tables module is switched off: render nothing.
        if (!class_exists(Kernel::class)) {
            return $data;
        }
        $kernel   = Kernel::instance();
        $registry = $kernel->registry();
        if (!$registry->isEnabled('tables')) {
            return $data;
        }
        $module = $registry->module('tables');
        if (!$module) {
            return $data;
        }

        try {
            Lang::loadModule($this->app, 'tables', $module->path());
            $id           = (int) $data['params']->get('table_id', 0);
            $data['html'] = $id > 0 ? Renderer::render(new ModuleContext('tables', $this->app, $kernel), $id) : '';
        } catch (\Throwable $e) {
            \Joomla\CMS\Log\Log::add('mod_uxstudio_table: ' . $e->getMessage(), \Joomla\CMS\Log\Log::ERROR, 'uxstudio');
            $data['html'] = '';
        }

        return $data;
    }
}
