<?php
/* +----------------------------------------------------------------------
 * | 控制台配置
 * +----------------------------------------------------------------------
 *
 */
return [
    'commands' => [
        // 宿主业务命令放这里（app/command/）。
        //
        // 框架级命令（async-task / api:perm-check 等）不在此注册：
        // 统一放 extend/wise/command/，命名空间 wise\command，
        // 由 extend/wise/extend.json 的 commands 节点声明，ExtendLoaderService 负责注册。

        // 官网「更新日志」栏目：初始化（模型/字段/栏目/模板绑定）+ 从升级包导入
        // 注：app/command/ 目录不随框架发包（见 src/.gitattributes），安装包内这些类不存在，
        //     ThinkPHP 对 commands 里不存在的类容错（php think 不报错）。
        \app\command\ChangelogInit::class,
        \app\command\ChangelogImport::class,
    ],
];
