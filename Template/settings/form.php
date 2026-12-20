<?php
$editing = isset($values['public_id']);
$resend = ($values['type'] ?? '') === 'resend';
?>
<div class="page-header">
    <h2><?= $editing ? t('Edit form') : t('Create form') ?> · <?= $this->text->e($projectName) ?></h2>
</div>

<div data-slot="settings-page" data-layout="split">
    <form method="post" action="<?= $this->url->href('PacketSettingsController', 'save', ['plugin' => 'Packet']) ?>">
        <?= $this->form->csrf() ?>
        <?= $this->form->hidden('project_id', $values) ?>
        <?= $this->form->hidden('public_id', $values) ?>
        <section data-slot="settings-section" data-own-actions>
            <?php if ($resend): ?><input type="hidden" name="type" value="resend"><?php endif ?>
            <header><h3><?= $resend ? t('Resend API') : t('Website') ?></h3></header>
            <div data-part="body">
                <div data-slot="setting" data-width="md">
                    <?= $this->form->label(t('Form name'), 'name') ?>
                    <p class="form-help" data-part="desc" id="packet-name-desc"><?= t('Shown in this list and on each task the form creates.') ?></p>
                    <div data-part="control">
                        <?= $this->form->text('name', $values, [], ['required', 'maxlength="100"', 'aria-describedby="packet-name-desc"']) ?>
                    </div>
                </div>
                <?php if ($resend): ?>
                    <p><?= t('Packet captures each email as one task. It does not deliver email.') ?></p>
                    <?php if (!$editing): ?>
                        <p><?= t('New forms start disabled. Save the server token shown after creation, review the destination, then enable submissions.') ?></p>
                    <?php endif ?>
                <?php else: ?>
                    <div data-slot="setting" data-width="lg">
                        <?= $this->form->label(t('Allowed website origin'), 'origin') ?>
                        <p class="form-help" data-part="desc" id="packet-origin-desc"><?= t('Use the scheme, host, and port of the page that contains the form.') ?></p>
                        <div data-part="control">
                            <?= $this->form->text('origin', $values, [], ['required', 'maxlength="270"', 'placeholder="https://www.example.org"', 'aria-describedby="packet-origin-desc"']) ?>
                        </div>
                    </div>
                    <div data-slot="setting" data-kind="list" data-width="full">
                        <?= $this->form->label(t('Fields'), 'fields') ?>
                        <p class="form-help" data-part="desc" id="packet-fields-desc">
                            <?= t('Enter one field per line using identifier | Label | type | requirement.') ?>
                            <?= t('Types are text, textarea, and email. Use required or optional.') ?>
                        </p>
                        <div data-part="control">
                            <?= $this->form->textarea('fields', $values, [], ['required', 'rows="6"', 'maxlength="4096"', 'aria-describedby="packet-fields-desc"']) ?>
                        </div>
                    </div>
                <?php endif ?>
            </div>
        </section>
        <section data-slot="settings-section" data-own-actions>
            <header><h3><?= t('Task destination') ?></h3></header>
            <div data-part="body">
                <?php if (!$editing): ?>
                    <div data-slot="setting" data-width="md">
                        <?= $this->form->label(t('Routing'), 'routing') ?>
                        <p class="form-help" data-part="desc" id="packet-routing-desc"><?= t('Inbox setup adds a swimlane and a project-wide column. Choose both fields below when using an existing destination.') ?></p>
                        <div data-part="control">
                            <?= $this->form->select('routing', [
                                'existing' => t('Choose an existing destination'),
                                'inbox' => t('Create or reuse Inbox'),
                            ], [], [], ['aria-describedby="packet-routing-desc"']) ?>
                        </div>
                    </div>
                <?php endif ?>
                <div data-slot="setting" data-width="md">
                    <?= $this->form->label(t('Swimlane'), 'swimlane_id') ?>
                    <p class="form-help" data-part="desc" id="packet-swimlane-desc"><?= t('New tasks land in this swimlane.') ?></p>
                    <div data-part="control">
                        <?= $this->form->select('swimlane_id', $lanes, $values, [], ['aria-describedby="packet-swimlane-desc"']) ?>
                    </div>
                </div>
                <div data-slot="setting" data-width="md">
                    <?= $this->form->label(t('Column'), 'column_id') ?>
                    <p class="form-help" data-part="desc" id="packet-column-desc"><?= t('New tasks land in this column.') ?></p>
                    <div data-part="control">
                        <?= $this->form->select('column_id', $columns, $values, [], ['aria-describedby="packet-column-desc"']) ?>
                    </div>
                </div>
                <div class="form-actions">
                    <button class="btn btn-blue" type="submit"><?= $editing ? t('Save form') : t('Create form') ?></button>
                    <?= $this->url->link(t('Back to forms'), 'PacketSettingsController', 'index', ['plugin' => 'Packet'], false, 'btn') ?>
                </div>
            </div>
        </section>
    </form>

    <?php if ($editing && $resend): ?>
        <section data-slot="settings-section" data-own-actions>
            <header><h3><?= t('Connect your server') ?></h3></header>
            <div data-part="body">
                <p><?= t('Send JSON with the Packet token as a Bearer credential. Keep this token on your server.') ?></p>
                <?php foreach (['action_url' => t('Resend POST URL'), 'base_url' => t('SDK base URL'), 'token' => t('Server token')] as $key => $label): ?>
                    <?php if (isset($connection[$key])): ?>
                        <div data-slot="setting" data-kind="readonly" data-width="full">
                            <label for="packet-<?= $key ?>"><?= $label ?></label>
                            <div data-part="control">
                                <input id="packet-<?= $key ?>" type="text" readonly autocomplete="off" value="<?= $this->text->e($connection[$key]) ?>">
                            </div>
                        </div>
                    <?php endif ?>
                <?php endforeach ?>
                <?php if (isset($connection['token'])): ?>
                    <p><?= t('Copy the token now. You cannot retrieve it later.') ?></p>
                <?php else: ?>
                    <form method="post" action="<?= $this->url->href('PacketSettingsController', 'save', ['plugin' => 'Packet']) ?>">
                        <?= $this->form->csrf() ?>
                        <?= $this->form->hidden('public_id', $values) ?>
                        <label><input type="checkbox" name="rotate" value="1" required> <?= t('Invalidate the current token immediately') ?></label>
                        <button class="btn" type="submit"><?= t('Rotate token') ?></button>
                    </form>
                <?php endif ?>
            </div>
        </section>
    <?php elseif ($editing): ?>
        <section data-slot="settings-section" data-own-actions>
            <header><h3><?= t('Connect your website') ?></h3></header>
            <div data-part="body">
                <div data-slot="setting" data-kind="readonly" data-width="full">
                    <label for="packet-action"><?= t('Form action URL') ?></label>
                    <p class="form-help" data-part="desc" id="packet-action-desc"><?= t('Post the form to this address.') ?></p>
                    <div data-part="control">
                        <input id="packet-action" type="text" readonly aria-describedby="packet-action-desc" value="<?= htmlspecialchars($action, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
                    </div>
                </div>
                <div data-slot="setting" data-kind="readonly" data-width="full">
                    <label for="packet-example"><?= t('Example HTML') ?></label>
                    <p class="form-help" data-part="desc" id="packet-example-desc"><?= t('Copy this markup into the page that holds the form.') ?></p>
                    <div data-part="control">
                        <textarea id="packet-example" rows="10" readonly aria-describedby="packet-example-desc"><?= htmlspecialchars($example, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></textarea>
                    </div>
                </div>
            </div>
        </section>
    <?php endif ?>

    <?php if ($editing): ?>
        <section data-slot="settings-section" data-own-actions>
            <header>
                <h3>
                    <?= t('Accept submissions') ?>
                    <span data-slot="pill" data-tone="<?= $values['enabled'] ? 'success' : 'neutral' ?>"><?= $values['enabled'] ? t('Enabled') : t('Disabled') ?></span>
                </h3>
            </header>
            <div data-part="body">
                <?php if ($values['enabled']): ?>
                    <p><?= t('This form is accepting submissions. Disable it to refuse new requests immediately.') ?></p>
                    <form method="post" action="<?= $this->url->href('PacketSettingsController', 'disable', ['plugin' => 'Packet']) ?>">
                        <?= $this->form->csrf() ?>
                        <?= $this->form->hidden('public_id', $values) ?>
                        <div class="form-actions">
                            <button class="btn" type="submit"><?= t('Disable form') ?></button>
                        </div>
                    </form>
                <?php else: ?>
                    <p><?= $resend
                        ? t('Save the server token and review the task destination before enabling submissions.')
                        : t('Review the allowed origin, fields, and task destination before enabling submissions.') ?></p>
                    <form method="post" action="<?= $this->url->href('PacketSettingsController', 'enable', ['plugin' => 'Packet']) ?>">
                        <?= $this->form->csrf() ?>
                        <?= $this->form->hidden('public_id', $values) ?>
                        <label><input type="checkbox" name="confirm" value="<?= $this->text->e($values['public_id']) ?>" required> <?= t('I have reviewed this form and want to accept submissions') ?></label>
                        <div class="form-actions">
                            <button class="btn btn-blue" type="submit"><?= t('Enable form') ?></button>
                        </div>
                    </form>
                <?php endif ?>
            </div>
        </section>
    <?php endif ?>
</div>
