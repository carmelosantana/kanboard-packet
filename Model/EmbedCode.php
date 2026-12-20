<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Model;

use Kanboard\Core\Base;
use Kanboard\Plugin\Packet\Http\IntakeRouter;

/** What a website needs to post to a form. The settings page and the MCP tools show the same. */
final class EmbedCode extends Base
{
    public function action(string $formId): string
    {
        return $this->helper->url->to(IntakeRouter::CONTROLLER, 'submit', ['plugin' => 'Packet', 'form_id' => $formId], '', true);
    }

    public function resend(): array
    {
        $url = $this->helper->url->to(IntakeRouter::CONTROLLER, 'resend', ['plugin' => 'Packet'], '', true);
        return [
            'action_url' => $url,
            'base_url' => str_ends_with($url, '/emails') ? substr($url, 0, -strlen('/emails')) : null,
        ];
    }

    public static function html(string $action, array $definitions): string
    {
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $lines = ['<form method="post" action="'.$escape($action).'" accept-charset="UTF-8">'];
        foreach ($definitions as $key => $field) {
            $required = $field['required'] ? ' required' : '';
            $name = ' name="'.$escape($key).'"';
            $lines[] = '  <label>'.$escape($field['label']);
            $lines[] = $field['type'] === 'textarea'
                ? '    <textarea'.$name.$required.'></textarea>'
                : '    <input type="'.$field['type'].'"'.$name.$required.'>';
            $lines[] = '  </label>';
        }
        $lines[] = '  <div hidden><input name="_intake_trap" autocomplete="off" tabindex="-1"></div>';
        $lines[] = '  <button type="submit">Send</button>';
        $lines[] = '</form>';
        return implode("\n", $lines);
    }
}
