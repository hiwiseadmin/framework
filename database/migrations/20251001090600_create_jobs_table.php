<?php
declare (strict_types=1);

use think\migration\Migrator;
use think\migration\db\Column;

/**
 * 队列任务表 jobs
 */
class CreateJobsTable extends Migrator
{
    public function up()
    {
        $table = $this->table('jobs', [
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_unicode_ci',
            'comment' => '队列任务表',
        ]);

        $table->addColumn(Column::string('tab', 50)->setDefault('')->setComment('配置分类'))
        ->addColumn(Column::string('queue', 255)->setDefault('default')->setComment('队列名称'))
        ->addColumn(Column::longText('payload')->setComment('任务载荷'))
        ->addColumn(Column::tinyInteger('attempts')->setUnsigned()->setDefault(0)->setComment('尝试次数'))
        ->addColumn(Column::integer('reserve_time')->setUnsigned()->setNullable()->setComment('保留时间戳（Unix 秒，NULL=未保留）'))
        ->addColumn(Column::integer('available_time')->setUnsigned()->setComment('可执行时间戳（Unix 秒）'))
        ->addColumn(Column::integer('create_time')->setUnsigned()->setComment('创建时间戳（Unix 秒）'))
        ->addIndex(['queue'], ['name' => 'idx_queue'])
        ->addIndex(['reserve_time'], ['name' => 'idx_reserve_time'])
        ->addIndex(['available_time'], ['name' => 'idx_available_time'])
        ->addIndex(['create_time'], ['name' => 'idx_create_time'])
        ->create();
    }
    
    public function down(): void
    {
        if ($this->hasTable('jobs')) {
            $this->table('jobs')->drop()->save();
        }
    }
}