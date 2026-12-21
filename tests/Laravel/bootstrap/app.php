<?php

use Illuminate\Foundation\Application;

// 不手动注册任何包，完全依靠 Laravel 的服务发现。
return Application::configure(basePath: dirname(__DIR__))->create();
