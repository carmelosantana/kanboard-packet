<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Test;

use InvalidArgumentException;
use Kanboard\Model\ColumnModel;
use Kanboard\Plugin\Packet\Model\FormStore;
use KanboardTests\units\Base;
use RuntimeException;

final class FormStoreTest extends Base
{
    private FormStore $forms;
    private int $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->forms = new FormStore($this->container);
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        \Kanboard\Plugin\Packet\Schema\version_1($this->container['db']->getConnection());
        $this->project = (int) $this->container['projectModel']->create(['name' => 'Website requests']);
    }

    public function testCreatesDisabledFormAtExistingDestinationAndCascadesOnDeletion(): void
    {
        $input = $this->settings();
        $id = $this->forms->create($input, false);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $id);
        $row = $this->forms->find($id);
        self::assertFalse($row['enabled']);
        self::assertSame($input['column_id'], $row['column_id']);
        self::assertSame('https://www.example.org', $row['origin']);
        self::assertSame([$row], $this->forms->list($this->project));
        self::assertTrue($this->forms->update($id, ['enabled' => true]));
        self::assertFalse($this->forms->find($id)['enabled']);
        self::assertTrue($this->forms->enable($id));
        self::assertTrue($this->forms->find($id)['enabled']);
        self::assertTrue($this->forms->update($id, ['enabled' => false]));
        self::assertTrue($this->forms->find($id)['enabled']);
        self::assertTrue($this->forms->disable($id));
        self::assertFalse($this->forms->find($id)['enabled']);

        $this->container['projectModel']->remove($this->project);
        self::assertNull($this->forms->find($id));
    }

    public function testInboxProvisioningReusesUnambiguousExactNames(): void
    {
        $first = $this->forms->find($this->forms->create($this->settings(), true));
        $second = $this->forms->find($this->forms->create($this->settings(), true));
        self::assertNotSame($first['public_id'], $second['public_id']);
        self::assertSame($first['swimlane_id'], $second['swimlane_id']);
        self::assertSame($first['column_id'], $second['column_id']);
        self::assertSame('Inbox', $this->container['swimlaneModel']->getById($first['swimlane_id'])['name']);
        self::assertSame('Inbox', $this->container['columnModel']->getById($first['column_id'])['title']);
    }

    public function testInboxProvisioningAsksForAnExplicitDestinationOnCaseVariants(): void
    {
        $this->container['columnModel']->create($this->project, 'inbox');
        $this->expectException(InvalidArgumentException::class);
        $this->forms->create($this->settings(), true);
    }

    public function testInboxProvisioningFailsWithInactiveLane(): void
    {
        $lane = $this->container['swimlaneModel']->create($this->project, 'Inbox');
        $this->container['swimlaneModel']->disable($this->project, $lane);
        $this->expectException(InvalidArgumentException::class);
        $this->forms->create($this->settings(), true);
    }

    public function testInboxRollsBackWhenSecondBoardWriteFails(): void
    {
        $settings = $this->settings();
        $columns = $this->createStub(ColumnModel::class);
        $columns->method('getAll')->willReturn([]);
        $columns->method('create')->willReturn(false);
        unset($this->container['columnModel']);
        $this->container['columnModel'] = $columns;

        try {
            $this->forms->create($settings, true);
            self::fail('A failed column write must roll back the new lane.');
        } catch (RuntimeException) {
            self::assertSame([], $this->forms->list($this->project));
            $lanes = $this->container['swimlaneModel']->getAll($this->project);
            self::assertNotContains('Inbox', array_column($lanes, 'name'));
        }
    }

    public function testRefusesCrossProjectCoordinatesAndPublicDestinations(): void
    {
        $config = $this->settings();
        $other = (int) $this->container['projectModel']->create(['name' => 'Other']);
        $column = (int) $this->container['columnModel']->getFirstColumnId($other);
        self::assertFalse($this->forms->destination($this->project, $config['swimlane_id'], $column));
        self::assertTrue($this->forms->destination($this->project, $config['swimlane_id'], $config['column_id']));
        $this->container['projectModel']->enablePublicAccess($this->project);
        self::assertFalse($this->forms->destination($this->project, $config['swimlane_id'], $config['column_id']));
        $this->expectException(InvalidArgumentException::class);
        $this->forms->create($config, false);
    }

    private function settings(): array
    {
        return [
            'name' => 'Contact form',
            'origin' => 'HTTPS://www.Example.org:443',
            'fields' => 'message|Message|textarea|required',
            'project_id' => $this->project,
            'swimlane_id' => $this->container['swimlaneModel']->getFirstActiveSwimlaneId($this->project),
            'column_id' => (int) $this->container['columnModel']->getFirstColumnId($this->project),
        ];
    }
}
