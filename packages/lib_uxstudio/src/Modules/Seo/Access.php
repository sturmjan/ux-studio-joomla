<?php

namespace Ux1\UxStudio\Modules\Seo;

use Joomla\CMS\User\User;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

\defined('_JEXEC') or die;

/** May this user edit the object? Checked on the same id that is written. */
final class Access
{
    public static function canEdit(User $user, DatabaseInterface $db, string $type, int $id): bool
    {
        if ($id <= 0 || $user->guest) {
            return false;
        }
        [$table, $owner, $extra] = match ($type) {
            'article'  => ['#__content', 'a.created_by', ''],
            'category' => ['#__categories', 'a.created_user_id', "a.extension = 'com_content'"],
            'menu'     => ['#__menu', '', 'a.client_id = 0'],
            default    => ['', '', ''],
        };
        if ($table === '') {
            return false;
        }
        $q = $db->createQuery()->select($db->quoteName(['a.id', 'a.checked_out']))->from($db->quoteName($table, 'a'))
            ->where($db->quoteName('a.id') . ' = :id')->bind(':id', $id, ParameterType::INTEGER);
        if ($owner !== '') {
            $q->select($db->quoteName($owner, 'owner'));
        }
        if ($type === 'menu') {
            $q->select($db->quoteName('t.id', 'menutype_id'))
                ->join('LEFT', $db->quoteName('#__menu_types', 't'), $db->quoteName('t.menutype') . ' = ' . $db->quoteName('a.menutype'));
        }
        if ($extra !== '') {
            $q->where($extra);
        }
        $row = $db->setQuery($q)->loadObject();
        if (!$row || ((int) $row->checked_out > 0 && (int) $row->checked_out !== (int) $user->id)) {
            return false;
        }
        if ($type === 'menu') {
            return $user->authorise('core.manage', 'com_menus') && $user->authorise('core.edit', 'com_menus.menu.' . (int) $row->menutype_id);
        }
        $asset = 'com_content.' . $type . '.' . $id;

        return $user->authorise('core.manage', 'com_content')
            && ($user->authorise('core.edit', $asset) || ((int) $row->owner === (int) $user->id && $user->authorise('core.edit.own', $asset)));
    }
}
