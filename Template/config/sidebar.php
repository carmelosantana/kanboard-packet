<?php if ($this->user->isAdmin()): ?>
    <li <?= $this->app->checkMenuSelection('PacketSettingsController', '', 'Packet') ?>>
        <?= $this->url->link('Packet', 'PacketSettingsController', 'index', ['plugin' => 'Packet']) ?>
    </li>
<?php endif ?>
