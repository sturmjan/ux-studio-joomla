<?php

namespace Ux1\UxStudio\Modules\Seo;

use Joomla\CMS\Form\Form;
use Joomla\CMS\Uri\Uri;
use Joomla\Event\Event;
use Ux1\UxStudio\Core\ModuleContext;

\defined('_JEXEC') or die;

/**
 * The "SEO" tab of the article, category and menu item forms in the administration and the live analysis panel on it.
 * Page title, meta description and robots stay Joomla's own fields.
 */
final class Editor
{
    private const FORMS = ['com_content.article' => 'article', 'com_categories.categorycom_content' => 'category', 'com_menus.item' => 'menu'];

    private const DATA = ['com_content.article' => 'article', 'com_categories.category' => 'category', 'com_menus.item' => 'menu'];

    public function __construct(private ModuleContext $ctx, private \Closure $config)
    {
    }

    public static function formXml(string $type): string
    {
        $field = static function (string $name, string $type, array $extra = [], string $inner = ''): string {
            $label = 'UXS_SEO_E_' . strtoupper($name);
            $attr  = '';
            foreach ($extra + ['label' => $label] as $key => $value) {
                $attr .= ' ' . $key . '="' . $value . '"';
            }

            return '<field name="' . $name . '" type="' . $type . '"' . $attr . ($inner === '' ? '/>' : '>' . $inner . '</field>');
        };
        $option = static fn (string $value, string $text): string => '<option value="' . $value . '">' . $text . '</option>';

        $main = ($type === 'category' ? $field('title', 'text', ['maxlength' => '300']) : '')
            . $field('keywords', 'text', ['maxlength' => '500', 'description' => 'UXS_SEO_E_KEYWORDS_DESC'])
            . $field('canonical', 'url', ['maxlength' => '2000', 'description' => 'UXS_SEO_E_CANONICAL_DESC', 'filter' => 'string'])
            . $field('score', 'hidden', ['default' => '0']);
        $social = $field('og_title', 'text', ['maxlength' => '300'])
            . $field('og_description', 'textarea', ['rows' => '3', 'maxlength' => '600'])
            . $field('og_image', 'media', ['types' => 'images', 'preview' => 'true'])
            . $field('x_separate', 'list', ['default' => '0'], $option('0', 'JNO') . $option('1', 'JYES'))
            . $field('x_title', 'text', ['maxlength' => '300', 'showon' => 'x_separate:1'])
            . $field('x_description', 'textarea', ['rows' => '3', 'maxlength' => '600', 'showon' => 'x_separate:1'])
            . $field('x_image', 'media', ['types' => 'images', 'showon' => 'x_separate:1'])
            . $field('x_card', 'list', ['default' => ''], $option('', 'JGLOBAL_USE_GLOBAL') . $option('summary_large_image', 'UXS_SEO_CARD_LARGE') . $option('summary', 'UXS_SEO_CARD_SMALL'));
        $robots = '';
        foreach (['noarchive', 'noimageindex', 'nosnippet'] as $flag) {
            $robots .= $field($flag, 'list', ['default' => '0'], $option('0', 'JNO') . $option('1', 'JYES'));
        }
        $robots .= $field('max_snippet', 'number', ['min' => '-1', 'max' => '1000'])
            . $field('max_video_preview', 'number', ['min' => '-1', 'max' => '1000'])
            . $field('max_image_preview', 'list', ['default' => ''], $option('', 'JGLOBAL_USE_GLOBAL') . $option('none', 'UXS_SEO_PREVIEW_NONE') . $option('standard', 'UXS_SEO_PREVIEW_STANDARD') . $option('large', 'UXS_SEO_PREVIEW_LARGE'));

        return '<form><fields name="uxsseo"><fieldset name="uxsseo" label="UXS_SEO_TAB">' . $main . $social . $robots . '</fieldset></fields></form>';
    }

    /** Stored row to form values. */
    public static function toForm(array $row): array
    {
        $out = [
            'title' => $row['title'] ?? '', 'keywords' => implode(', ', $row['keywords'] ?? []), 'canonical' => $row['canonical'] ?? '',
            'score' => $row['score'] ?? 0, 'og_title' => $row['og']['title'] ?? '', 'og_description' => $row['og']['description'] ?? '',
            'og_image' => $row['og']['image_url'] ?? '', 'x_separate' => isset($row['x']['use_og']) && !$row['x']['use_og'] ? '1' : '0',
            'x_title' => $row['x']['title'] ?? '', 'x_description' => $row['x']['description'] ?? '', 'x_image' => $row['x']['image_url'] ?? '', 'x_card' => $row['x']['card'] ?? '',
        ];
        foreach (['noarchive', 'noimageindex', 'nosnippet'] as $flag) {
            $out[$flag] = !empty($row['robots'][$flag]) ? '1' : '0';
        }
        foreach (['max_snippet', 'max_video_preview', 'max_image_preview'] as $key) {
            $out[$key] = $row['robots'][$key] ?? '';
        }

        return $out;
    }

    /** Form values to the stored row (sanitised). */
    public static function fromForm(array $in): array
    {
        $scalar = static fn (string $key): string => isset($in[$key]) && \is_scalar($in[$key]) ? (string) $in[$key] : '';
        $robots = [];
        foreach (['noarchive', 'noimageindex', 'nosnippet', 'max_snippet', 'max_video_preview', 'max_image_preview'] as $key) {
            $robots[$key] = $scalar($key);
        }

        return Clean::row([
            'title' => $scalar('title'), 'keywords' => $scalar('keywords'), 'canonical' => $scalar('canonical'), 'score' => $scalar('score'),
            'robots' => $robots,
            'og' => ['title' => $scalar('og_title'), 'description' => $scalar('og_description'), 'image_url' => $scalar('og_image')],
            'x' => [
                'title' => $scalar('x_title'), 'description' => $scalar('x_description'), 'image_url' => $scalar('x_image'),
                'card' => $scalar('x_card'), 'use_og' => $scalar('x_separate') === '1' ? '0' : '1',
            ],
        ]);
    }

    public function onContentPrepareForm(Event $event): void
    {
        $form = $event->getArgument('subject') ?? $event->getArgument('form') ?? $event->getArgument(0);
        if (!$form instanceof Form || !isset(self::FORMS[$form->getName()])) {
            return;
        }
        $form->load(self::formXml(self::FORMS[$form->getName()]), false);
    }

    public function onContentPrepareData(Event $event): void
    {
        $context = (string) ($event->getArgument('context') ?? $event->getArgument(0));
        $data    = $event->getArgument('data') ?? $event->getArgument('subject') ?? $event->getArgument(1);
        if (!isset(self::DATA[$context]) || !\is_object($data) || isset($data->uxsseo)) {
            return;
        }
        $id = (int) ($data->id ?? 0);
        if ($id > 0) {
            $data->uxsseo = self::toForm((new MetaStore($this->ctx->db()))->get(self::DATA[$context], $id));
        }
    }

    /** Saves the tab of the just saved object. */
    public function save(string $type, object $item, mixed $data): void
    {
        $fields = \is_array($data) ? ($data['uxsseo'] ?? null) : null;
        // Only for menu items: saving something else in the same request (a category created from the article form)
        // must not receive the tab of the object on screen.
        if ($fields === null && $type === 'menu' && $this->ctx->app()->getInput()->getCmd('option') === 'com_menus') {
            // The menu item model sends no data with its event: take the submitted form.
            $posted = $this->ctx->app()->getInput()->post->get('jform', [], 'array');
            $fields = $posted['uxsseo'] ?? null;
        }
        $id   = (int) ($item->id ?? 0);
        $user = $this->ctx->app()->getIdentity();
        if (!\is_array($fields) || $id <= 0 || !$user || !Access::canEdit($user, $this->ctx->db(), $type, $id)) {
            return;
        }
        (new MetaStore($this->ctx->db()))->save($type, $id, self::fromForm($fields));
    }

    /** Loads the analysis panel on the edit screens. */
    public function onBeforeCompileHead(Event $event): void
    {
        $app   = $this->ctx->app();
        $input = $app->getInput();
        $type  = [
            'com_content.article' => 'article', 'com_categories.category' => 'category', 'com_menus.item' => 'menu',
        ][$input->getCmd('option') . '.' . $input->getCmd('view')] ?? '';
        $user  = $app->getIdentity();
        if ($type === '' || $input->getCmd('layout') !== 'edit' || !$user || $user->guest
            || ($type === 'category' && $input->getCmd('extension', 'com_content') !== 'com_content')) {
            return;
        }
        $id     = $input->getInt('id');
        $config = ($this->config)();
        $loader = new Loader($this->ctx->db());
        $page   = null;
        if ($id > 0 && Access::canEdit($user, $this->ctx->db(), $type, $id)) {
            $page = match ($type) {
                'article'  => $loader->article($id),
                'category' => $loader->category($id),
                default    => $loader->menu($id),
            };
        }
        $page ??= new Page();
        $kind = $type === 'menu' ? ($page->kind === 'home' ? 'home' : 'page') : $type;
        $page->kind = $kind;
        $vars   = new Variables($config);
        $values = [];
        foreach (Variables::NAMES as $name) {
            $values[$name] = $name === 'sep' ? $config->separator() : $vars->replace('%' . $name . '%', $page);
        }
        $resolver = new Resolver($config, $page);
        $image    = $page->id ? $resolver->image() : null;

        $app->getDocument()->addScriptOptions('uxsseo', [
            'type'        => $type,
            'locale'      => $app->getLanguage()->getTag(),
            'siteName'    => (string) $app->get('sitename'),
            'siteUrl'     => Uri::root(),
            'url'         => $page->id ? $resolver->permalink() : Uri::root(),
            'vars'        => $values,
            'template'    => ['title' => $config->template($kind, 'title'), 'description' => $config->template($kind, 'desc')],
            'separator'   => $config->separator(),
            'image'       => $image['url'] ?? '',
            'title'       => $page->title,
            'description' => $page->nativeDescription,
            'messages'    => $app->getLanguage()->getTag() === 'cs-CZ' ? 'cs' : 'en',
        ]);
        $this->ctx->useStyle('editor.css');
        $this->ctx->useScript('editor.js', ['defer' => true], ['core']);
    }
}
