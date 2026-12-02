<?php

/**
 * 控制器解析器测试夹具
 *
 * 模拟真实插件结构：根级（后台为主）+ index 级（前台为主），
 * 并刻意让 `Both` 同时存在于两级，用于固化「根级优先」契约。
 */

namespace plugin\fixture\controller {
    class RootOnly
    {
    }

    class Both
    {
    }

    class SuffixedController
    {
    }
}

namespace plugin\fixture\controller\index {
    class IndexOnly
    {
    }

    class Both
    {
    }
}

namespace plugin\fixture\controller\admin {
    class Page
    {
    }
}
