<?php
/* +----------------------------------------------------------------------
 * | 控制台配置
 * +----------------------------------------------------------------------
 *
 */
return [
    'commands' => [
        // 项目自有业务命令（app/command/）在此追加：\app\command\YourCommand::class。
        //
        // 框架级命令（async-task / api:perm-check 等）不在此注册：
        // 统一放 extend/wise/command/，命名空间 wise\command，
        // 由 extend/wise/extend.json 的 commands 节点声明，ExtendLoaderService 负责注册。
        //
        // 宿主私有命令（官网维护命令等）不在此注册：
        // 统一放 extend/host/command/，命名空间 host\command，
        // 由 extend/host/extend.json 的 commands 节点声明；该目录不随框架发包，
        // 本文件因此可以保持为固定内容，不引用任何不随包发行的类。
    ],
];
