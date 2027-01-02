import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');

/**
 * 回归：admin.js 用 `Object.assign(window, {...})` 把模块函数挂到全局，
 * 供 HTML 的 inline onclick 调用。若某个标识符只在挂载清单里、却漏了 import
 * 或本文件定义，ESM 模块在运行时抛 ReferenceError 并整体中断——登录按钮
 * 的 doLogin 等全部失效，页面表现为「登录不了」。node --check 查不出这类
 * 错误（语法合法），所以必须静态核对。
 */
test('admin.js window 挂载的所有标识符都已 import 或在本文件定义', () => {
    const src = fs.readFileSync(path.join(ROOT, 'public/assets/admin.js'), 'utf8');

    const imported = new Set();
    const importRe = /import\s*\{([\s\S]*?)\}\s*from\s*['"][^'"]+['"]/g;
    let m;
    while ((m = importRe.exec(src)) !== null) {
        m[1].split(',').map(s => s.trim()).filter(Boolean).forEach(n => imported.add(n));
    }
    const declared = new Set();
    for (const re of [/function\s+([A-Za-z_$][\w$]*)/g, /(?:const|let|var|class)\s+([A-Za-z_$][\w$]*)/g]) {
        let d;
        while ((d = re.exec(src)) !== null) declared.add(d[1]);
    }

    const mountBlock = (src.match(/Object\.assign\(window,\s*\{([\s\S]*?)\}\);/) || [])[1];
    assert.ok(mountBlock, 'admin.js 应包含 Object.assign(window, {...}) 挂载块');
    const mounted = mountBlock.split('\n').flatMap(line => {
        const code = line.replace(/\/\/.*/, '');
        return code.split(',').map(s => s.trim().replace(/,$/, '')).filter(s => /^[A-Za-z_$][\w$]*$/.test(s));
    });
    assert.ok(mounted.length > 50, '挂载清单不应异常缩小（解析失败？）');

    const missing = mounted.filter(n => !imported.has(n) && !declared.has(n));
    assert.deepEqual(missing, [], '以下标识符被挂到 window 但未定义，会导致 admin.js 运行时中断');
});

/**
 * 回归：队列统计徽标用字符串拼接生成 inline onclick。之前把结尾写成
 * `\\')"`（单引号开头、双引号结尾）生成 `onclick="fn('x")"`，浏览器解析该
 * 属性时抛 SyntaxError，点击徽标无效。直接模拟拼接并求值，捕获引号错误。
 */
/**
 * 回归：队列面板只在 i18n-changed 回调里加载过，doSwitch('data-config') 漏了，
 * 导致切到数据管理页时队列永远显示默认的「队列为空」（即使 API 有数据）。
 */
test('data-config tab 切换时会加载回写队列', () => {
    const src = fs.readFileSync(path.join(ROOT, 'public/assets/admin.js'), 'utf8');
    const line = src.split('\n').find(l => /if \(name === 'data-config'\)/.test(l));
    assert.ok(line, '应能找到 doSwitch 的 data-config 分支');
    assert.match(line, /loadWritebackQueue\(/, '切到数据管理 tab 必须调用 loadWritebackQueue');
    assert.match(line, /loadSystemInfo\(/, '数据表清单、备份列表与操作按钮显隐依赖 loadSystemInfo');
    const i18nLine = src.split('\n').find(l => /else if \(tabName === 'data-config'\)/.test(l));
    assert.ok(i18nLine, '应能找到 i18n-changed 的 data-config 分支');
    assert.match(i18nLine, /loadSystemInfo\(/, '语言切换时同样需要刷新数据管理页');
    assert.match(i18nLine, /loadWritebackQueue\(/, '语言切换时同样需要刷新回写队列');
});

test('system-setup tab 包含平铺设置行与系统信息', () => {
    const html = fs.readFileSync(path.join(ROOT, 'templates/admin.html'), 'utf8');
    const start = html.indexOf('<div id="tab-system-setup"');
    assert.ok(start > 0, 'admin.html 应有 #tab-system-setup');
    const end = html.indexOf('<div id="tab-data-config"', start);
    const tab = html.slice(start, end);
    assert.equal((tab.match(/class="setup-row"/g) || []).length, 5, '应有 5 项平铺设置行（含显示时区）');
    for (const id of ['stale-tag-cleanup-toggle', 'backfill-tag-toggle', 'tag-log-keyword',
        'apilog-set-level', 'sys-tz-input', 'sys-migrate-mode']) {
        assert.ok(tab.includes('id="' + id + '"'), '系统设置页缺少 #' + id);
    }
    const infoPos = tab.indexOf('id="setup-system-info-section"');
    const settingsPos = tab.indexOf('id="setup-settings-section"');
    const tzPos = tab.indexOf('id="setup-timezone-row"');
    assert.ok(infoPos > 0 && settingsPos > infoPos, '系统信息区域应在系统设置区域上方');
    assert.ok(tzPos > settingsPos, '显示时区应并入系统设置区域');
    const platformStart = html.indexOf('<div id="tab-platform-config"');
    const platformTab = html.slice(platformStart, start);
    assert.ok(!platformTab.includes('stale-tag-cleanup-toggle'), '平台管理页不应残留系统设置控件');
    const infoTab = html.slice(end);
    assert.ok(!infoTab.includes('sys-tz-input'), '数据管理页不应残留系统信息表');
    assert.ok(infoTab.includes('sys.panel_database'), '数据管理页应保留数据库面板');
});

test('system-setup tab 切换时会加载平台配置与系统信息', () => {
    const src = fs.readFileSync(path.join(ROOT, 'public/assets/admin.js'), 'utf8');
    const line = src.split('\n').find(l => /if \(name === 'system-setup'\)/.test(l));
    assert.ok(line, '应能找到 doSwitch 的 system-setup 分支');
    assert.match(line, /loadSystemSetup\(/, '切到系统设置 tab 必须调用 loadSystemSetup');
});

test('ci.system-setup 权限接入菜单显隐', () => {
    const admin = fs.readFileSync(path.join(ROOT, 'public/assets/admin.js'), 'utf8');
    const system = fs.readFileSync(path.join(ROOT, 'public/assets/modules/system.js'), 'utf8');
    assert.match(admin, /hasPermission\('ci\.system-setup'\)/, '菜单显隐需识别 ci.system-setup');
    assert.doesNotMatch(system, /hasPermission\('ci\.platform-config'\)\s*\|\|\s*setupOk/, '平台配置区块不应由系统设置页权限代为放行');
    assert.doesNotMatch(system, /hasPermission\('ci\.system'\)\s*\|\|\s*setupOk/, '系统信息区块不应由系统设置页权限代为放行');
});

test('侧栏系统设置位于数据管理下方', () => {
    const html = fs.readFileSync(path.join(ROOT, 'templates/admin.html'), 'utf8');
    const platform = html.indexOf('data-tab="platform-config"');
    const info = html.indexOf('data-tab="data-config"');
    const setup = html.indexOf('data-tab="system-setup"');
    assert.ok(platform > 0 && info > platform && setup > info, '侧栏顺序应为平台管理、数据管理、系统设置');
});

test('角色表单合并内置隐含规则与数据库隐含规则', () => {
    const src = fs.readFileSync(path.join(ROOT, 'public/assets/modules/roles.js'), 'utf8');
    assert.match(src, /data\.builtin_implied/, '角色表单应读取 builtin_implied');
    assert.match(src, /dbImplied/, '角色表单应合并数据库 implied');
});

test('角色表单父子权限双向级联', () => {
    const src = fs.readFileSync(path.join(ROOT, 'public/assets/modules/roles.js'), 'utf8');
    assert.match(src, /PERM_PARENT_MAP/, '应维护子权限到父权限的映射');
    assert.match(src, /PERM_CHILDREN_MAP/, '应维护父权限到子权限的映射');
    assert.match(src, /export function computePermCascade/, '应由统一函数计算勾选变化');
    assert.match(src, /export function expandImpliedKeys/, '应实现隐含权限闭包展开');
    assert.equal((src.match(/cascadeCheck\(/g) || []).length, 4, '勾选入口应统一调用双向级联');
});

test('权限勾选规则：父子联动与取消不连带', async () => {
    globalThis.localStorage = { getItem() { return null; }, setItem() {} };
    globalThis.sessionStorage = { getItem() { return null; }, setItem() {}, removeItem() {} };
    globalThis.document = { addEventListener() {}, getElementById() { return null; }, querySelectorAll() { return []; } };
    globalThis.window = globalThis;
    const mod = await import('../../public/assets/modules/roles.js');
    const parentMap = {
        'ci.system-setup': 'ci.settings', 'ci.platform-config': 'ci.settings', 'ci.system': 'ci.settings',
        'ci.users.list': 'ci.users.manage', 'ci.users.password': 'ci.users.manage', 'ci.users.manage_admin': 'ci.users.manage',
        'cd.deploy.single': 'cd.deploy-manage', 'cd.deploy.docker': 'cd.deploy-manage', 'cd.deploy.k8s': 'cd.deploy-manage',
    };
    const childrenMap = {
        'ci.settings': ['ci.system-setup', 'ci.platform-config', 'ci.system'],
        'ci.users.manage': ['ci.users.list', 'ci.users.password', 'ci.users.manage_admin'],
        'cd.deploy-manage': ['cd.deploy.single', 'cd.deploy.docker', 'cd.deploy.k8s'],
    };
    const implied = {
        'ci.platform-config': ['ci.settings'],
        'ci.system': ['ci.settings'],
        'ci.system-setup': ['ci.settings'],
        'ci.users.list': ['ci.users.manage'],
        'cd.deploy.single': ['cd.deploy-manage'],
    };
    const run = (key, checked, checkedKeys, autoKeys) => {
        const res = mod.computePermCascade(key, checked, parentMap, childrenMap, implied, checkedKeys || [], autoKeys || []);
        return { changes: Object.fromEntries(res.changes), auto: Array.from(res.autoKeys).sort() };
    };

    assert.deepEqual(run('ci.settings', true).changes, {
        'ci.settings': true, 'ci.system-setup': true, 'ci.platform-config': true, 'ci.system': true,
    }, '选择一级菜单应自动全选子菜单');
    assert.deepEqual(run('ci.platform-config', true).changes, { 'ci.platform-config': true, 'ci.settings': true }, '选择子菜单应只自动选中一级菜单，不连带兄弟菜单');
    assert.deepEqual(run('ci.platform-config', false).changes, { 'ci.platform-config': false }, '取消子菜单只取消自身，不连带其他权限');
    assert.deepEqual(run('ci.settings', false).changes, {
        'ci.settings': false, 'ci.system-setup': false, 'ci.platform-config': false, 'ci.system': false,
    }, '取消一级菜单应取消全部子菜单');
    assert.deepEqual(run('ci.users.list', true).changes, { 'ci.users.list': true, 'ci.users.manage': true }, '隐含规则只带出目标本身');
    assert.deepEqual(run('cd.deploy.single', true).changes, { 'cd.deploy.single': true, 'cd.deploy-manage': true }, '选择部署子项不连带其他部署方式');

    const checkedChild = run('ci.platform-config', true);
    const uncheckedChild = run('ci.platform-config', false, ['ci.platform-config', 'ci.settings'], checkedChild.auto);
    assert.deepEqual(uncheckedChild.changes, { 'ci.platform-config': false, 'ci.settings': false }, '取消子菜单后应回收自动带上的父级权限');
    assert.deepEqual(uncheckedChild.auto, [], '回收后不再有自动选中项');

    const checkedSetup = run('ci.system-setup', true);
    assert.deepEqual(checkedSetup.changes, { 'ci.system-setup': true, 'ci.settings': true }, '选择系统设置页只自动选中一级菜单，不连带同组其他子菜单');
    const uncheckedSetup = run('ci.system-setup', false, ['ci.system-setup', 'ci.settings'], checkedSetup.auto);
    assert.deepEqual(uncheckedSetup.changes, {
        'ci.system-setup': false, 'ci.settings': false,
    }, '取消系统设置页应回收其自动带出的父级');

    const checkedSystem = run('ci.system', true);
    const keepParent = run('ci.platform-config', false, ['ci.platform-config', 'ci.system', 'ci.settings'], ['ci.settings']);
    assert.deepEqual(keepParent.changes, { 'ci.platform-config': false }, '仍有其他子菜单选中时父级应保留');

    const checkedParent = run('ci.settings', true);
    const uncheckOneChild = run('ci.platform-config', false, ['ci.settings', 'ci.system-setup', 'ci.platform-config', 'ci.system'], checkedParent.auto);
    assert.deepEqual(uncheckOneChild.changes, { 'ci.platform-config': false }, '取消父级下单个子菜单只移除该子菜单');
    const uncheckLastChild = run('ci.system', false, ['ci.settings', 'ci.system'], ['ci.system']);
    assert.deepEqual(uncheckLastChild.changes, { 'ci.system': false, 'ci.settings': false }, '父级下子菜单全部取消后应回收父级权限');
    assert.ok(checkedSystem.auto.includes('ci.settings'));
});

test('角色表单对非 super_admin 隐藏系统设置页权限', () => {
    const src = fs.readFileSync(path.join(ROOT, 'public/assets/modules/roles.js'), 'utf8');
    assert.match(src, /getRole\(\) === 'super_admin' \|\| p\.perm_key !== 'ci\.system-setup'/, '非 super_admin 的角色表单不应列出系统设置页权限');
    assert.match(src, /export function computeLockedPermKeys/, '应由统一函数计算由不可见权限推导出的锁定项');
    assert.match(src, /locked \? ' disabled'/, '由不可见权限推导的勾选框应禁用');
    assert.match(src, /role\.perm_locked_by_super_admin/, '锁定项应显示提示文案');
});

test('非 super_admin 角色表单锁定系统设置页推导出的父级权限', async () => {
    globalThis.localStorage = { getItem() { return null; }, setItem() {} };
    globalThis.sessionStorage = { getItem() { return null; }, setItem() {}, removeItem() {} };
    globalThis.document = { addEventListener() {}, getElementById() { return null; }, querySelectorAll() { return []; } };
    globalThis.window = globalThis;
    const mod = await import('../../public/assets/modules/roles.js');
    const parentMap = { 'ci.system-setup': 'ci.settings', 'ci.platform-config': 'ci.settings' };
    const implied = { 'ci.system-setup': ['ci.settings'], 'ci.platform-config': ['ci.settings'] };
    const locked = mod.computeLockedPermKeys(
        ['ci.system-setup', 'ci.settings'], ['ci.system-setup'], parentMap, implied
    );
    assert.deepEqual(Array.from(locked).sort(), ['ci.settings'], '角色持有系统设置页权限时其父级权限应锁定');
    const none = mod.computeLockedPermKeys(
        ['ci.platform-config', 'ci.settings'], ['ci.system-setup'], parentMap, implied
    );
    assert.deepEqual(Array.from(none), [], '角色不含不可见权限时不应锁定任何勾选框');
    const zh = fs.readFileSync(path.join(ROOT, 'lang/zh_CN/messages.php'), 'utf8');
    const en = fs.readFileSync(path.join(ROOT, 'lang/en/messages.php'), 'utf8');
    assert.ok(zh.includes("'role.perm_locked_by_super_admin'"), '中文翻译应包含锁定提示');
    assert.ok(en.includes("'role.perm_locked_by_super_admin'"), '英文翻译应包含锁定提示');
});

test('旧 hash #/system-info 映射到数据管理页', () => {
    const router = fs.readFileSync(path.join(ROOT, 'public/assets/core/router.js'), 'utf8');
    assert.match(router, /name === 'system-info' \? 'data-config'/, '旧地址 system-info 应兼容映射到 data-config');
});

test('系统设置页权限不连带勾选同组其他子菜单', () => {
    const cfg = fs.readFileSync(path.join(ROOT, 'config/AppConfig.php'), 'utf8');
    assert.match(cfg, /PERM_CI_SYSTEM_SETUP\s*=> \[self::PERM_CI_SETTINGS\],/, '系统设置页隐含规则只包含所属一级菜单');
    assert.doesNotMatch(cfg, /PERM_CI_SYSTEM_SETUP\s*=> \[[^\]]*PERM_CI_PLATFORM_CONFIG/, '系统设置页不应隐含平台管理');
});

test('OIDC/SSO 配置卡片默认展开', () => {
    const html = fs.readFileSync(path.join(ROOT, 'templates/admin.html'), 'utf8');
    const css = fs.readFileSync(path.join(ROOT, 'public/assets/admin.css'), 'utf8');
    assert.ok(html.includes('<div class="mode-card open" id="oidc-card"'), 'OIDC 卡片应默认带展开类');
    assert.match(html, /<span class="pc-caret">▾<\/span>\s*<span class="mode-card-title" data-i18n="oidc\.title">/, 'OIDC 默认展开时箭头应朝下');
    assert.match(css, /#oidc-body \{ display:block; \}/, 'OIDC 内容默认显示');
    assert.match(css, /#oidc-card:not\(\.open\) #oidc-body \{ display:none; \}/, '折叠态隐藏 OIDC 内容');
});

test('compose 注释只保留一个 CD 数据卷挂载', () => {
    const compose = fs.readFileSync(path.join(ROOT, 'docker-compose.yml'), 'utf8');
    assert.ok(compose.includes('#      - cd_data:/data'), 'CD 注释应保留数据卷挂载');
    assert.ok(!compose.includes('config/data:/data'), 'CD 注释不应同时保留旧的目录挂载候选');
});

test('立即执行的结果提示显示在按钮下方', () => {
    const css = fs.readFileSync(path.join(ROOT, 'public/assets/admin.css'), 'utf8');
    assert.match(css, /\.setup-row \.mode-card-actions \{[^}]*flex-direction:column;/, '按钮与结果提示应上下排列，提示出现时按钮不左移');
});

test('修改密码提示元素 id 唯一', () => {
    const html = fs.readFileSync(path.join(ROOT, 'templates/admin.html'), 'utf8');
    const users = fs.readFileSync(path.join(ROOT, 'public/assets/modules/users.js'), 'utf8');
    assert.equal((html.match(/id="pwd-msg"/g) || []).length, 1, '页面内 pwd-msg id 必须唯一');
    assert.ok(html.includes('id="self-pwd-msg"'), '当前用户改密表单应使用独立提示元素');
    assert.ok(users.includes("getElementById('self-pwd-msg')"), '当前用户改密应写入独立提示元素');
});

test('系统信息接口失败时仍绑定时区保存与数据库按钮显隐', () => {
    const src = fs.readFileSync(path.join(ROOT, 'public/assets/modules/system.js'), 'utf8');
    const html = fs.readFileSync(path.join(ROOT, 'templates/admin.html'), 'utf8');
    const fetchIdx = src.indexOf("fetch('/api/admin/data_config'");
    assert.ok(fetchIdx > 0, '应保留系统信息请求');
    assert.ok(src.indexOf('tzSave.onclick = saveDisplayTimezone') > 0
        && src.indexOf('tzSave.onclick = saveDisplayTimezone') < fetchIdx, '时区保存绑定应在请求之前完成');
    assert.ok(src.indexOf("btn.style.display = (getRole() === 'super_admin')") > 0
        && src.indexOf("btn.style.display = (getRole() === 'super_admin')") < fetchIdx, '同步库结构按钮显隐应在请求之前完成');
    assert.ok(src.indexOf("bbtn.style.display = (getRole() === 'super_admin')") > 0
        && src.indexOf("bbtn.style.display = (getRole() === 'super_admin')") < fetchIdx, '备份按钮显隐应在请求之前完成');
    assert.match(src, /catch\(e\) \{[\s\S]*?applyTzToUI\(window\.DG_TZ \|\| 'UTC'\)/, '请求失败时应回填当前显示时区');
    assert.match(html, /id="sys-migrate-btn"[^>]*style="display:none;"/, '同步库结构按钮默认隐藏');
    assert.match(html, /id="sys-backup-btn"[^>]*style="display:none;"/, '备份按钮默认隐藏');
});

test('监测页 Jenkins 与集成服务不可达统一提示 API 不可达', () => {
    const src = fs.readFileSync(path.join(ROOT, 'public/assets/modules/monitor.js'), 'utf8');
    assert.match(src, /s\.ci === 'jenkins'/, '应保留 Jenkins 探测分支');
    assert.match(src, /const statKey = ok \? 'common\.enabled' : \(na \? 'common\.na' : 'monitor\.git_unreachable'\)/, 'Jenkins 不可达应复用 API 不可达文案');
    assert.match(src, /const hKey = hOk \? 'common\.ok' : \(hOkRaw === null \? 'common\.not_configured' : 'monitor\.git_unreachable'\)/, '集成服务不可达应复用 API 不可达文案');
});

test('一级菜单系统配置的标识、路由与翻译', () => {
    const router = fs.readFileSync(path.join(ROOT, 'public/assets/core/router.js'), 'utf8');
    const html = fs.readFileSync(path.join(ROOT, 'templates/admin.html'), 'utf8');
    const admin = fs.readFileSync(path.join(ROOT, 'public/assets/admin.js'), 'utf8');
    const zh = fs.readFileSync(path.join(ROOT, 'lang/zh_CN/messages.php'), 'utf8');
    const en = fs.readFileSync(path.join(ROOT, 'lang/en/messages.php'), 'utf8');
    assert.match(router, /'system-configure-group':\s*\{ title: 'sys\.menu_system_configure', icon: '⚙️', parent: null \}/, '一级菜单路由应使用 system-configure-group 与新的翻译键');
    assert.match(router, /'platform-config':\s*\{ title: 'sys\.tab_platform', parent: 'system-configure-group' \}/, '平台管理面包屑应挂载到系统配置分组');
    assert.match(router, /'data-config':\s*\{ title: 'sys\.tab_data_config', parent: 'system-configure-group' \}/, '数据管理面包屑应挂载到系统配置分组');
    assert.ok(html.includes('id="menu-group-system-configure"'), '菜单组元素 id 应改为 menu-group-system-configure');
    assert.ok(html.includes('onclick="toggleSystemConfigureMenu()"'), '菜单组点击应调用 toggleSystemConfigureMenu');
    assert.ok(html.includes('data-i18n="sys.menu_system_configure">系统配置'), '一级菜单文案应为系统配置');
    assert.ok(admin.includes("document.getElementById('menu-group-system-configure')"), '菜单显隐与折叠应使用新的菜单组 id');
    assert.ok(zh.includes("'sys.menu_system_configure' => '系统配置'"), '中文翻译应为系统配置');
    assert.ok(en.includes("'sys.menu_system_configure' => 'System Configuration'"), '英文翻译应为 System Configuration');
    assert.ok(!zh.includes("'sys.menu'"), '旧翻译键 sys.menu 应移除');
});

test('系统设置页面包屑与显示时区权限', () => {
    const router = fs.readFileSync(path.join(ROOT, 'public/assets/core/router.js'), 'utf8');
    const system = fs.readFileSync(path.join(ROOT, 'public/assets/modules/system.js'), 'utf8');
    const html = fs.readFileSync(path.join(ROOT, 'templates/admin.html'), 'utf8');
    const css = fs.readFileSync(path.join(ROOT, 'public/assets/admin.css'), 'utf8');
    assert.match(router, /'system-setup':\s*\{ title: 'sys\.tab_setup', parent: 'system-configure-group' \}/, '系统设置页面包屑应挂载到系统配置分组');
    assert.ok(html.includes('id="setup-settings-rows"'), '四项设置行应有独立容器');
    assert.match(system, /settingsSection\.style\.display = \(platformOk \|\| systemOk\)/, '系统设置区应对平台管理与数据管理权限均可见');
    assert.match(system, /settingsRows\.style\.display = platformOk/, '四项设置行应受平台管理权限控制');
    assert.match(system, /timezoneRow\.style\.display = systemOk/, '显示时区应受数据管理权限控制');
    assert.match(css, /\.setup-row \.mode-save-status \{[^}]*flex-shrink:1; min-width:0;/, '长状态文本应允许收缩换行');
});

test('队列徽标 inline onclick 拼接出的 JS 可被解析', () => {
    const line = fs.readFileSync(path.join(ROOT, 'public/assets/modules/system.js'), 'utf8')
        .split('\n').find(l => l.includes("onclick=\"filterWritebackStatus"));
    assert.ok(line, '应能找到徽标 onclick 拼接行');
    // 安全提取：该行是 `return '...onclick="filterWritebackStatus(\'' + k + '\')"....'`
    // 把 k 当作 'pending'，按其 JS 字符串字面量求值出这段字符串
    const expr = line.trim().replace(/^return\s*/, '').replace(/\+ k \+/g, "+ 'pending' +");
    // eslint-disable-next-line no-new-func
    const html = new Function('return ' + expr)();
    const attrMatch = html.match(/onclick="([^"]*)"/);
    assert.ok(attrMatch, '生成的 onclick 属性值引号必须成对（否则浏览器 SyntaxError）: ' + html);
    const js = attrMatch[1];
    assert.doesNotThrow(() => new Function(js), 'onclick 的 JS 体应可被解析: ' + js);
    assert.equal(js, "filterWritebackStatus('pending')", 'onclick 应形如 filterWritebackStatus(\'pending\')');
});
