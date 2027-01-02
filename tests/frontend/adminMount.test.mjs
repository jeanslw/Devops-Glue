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
 * 回归：队列面板只在 i18n-changed 回调里加载过，doSwitch('system-info') 漏了，
 * 导致切到数据管理页时队列永远显示默认的「队列为空」（即使 API 有数据）。
 */
test('system-info tab 切换时会加载回写队列', () => {
    const src = fs.readFileSync(path.join(ROOT, 'public/assets/admin.js'), 'utf8');
    const line = src.split('\n').find(l => /if \(name === 'system-info'\)/.test(l));
    assert.ok(line, '应能找到 doSwitch 的 system-info 分支');
    assert.match(line, /loadWritebackQueue\(/, '切到数据管理 tab 必须调用 loadWritebackQueue');
    assert.match(line, /loadSystemInfo\(/, '数据表清单、备份列表与操作按钮显隐依赖 loadSystemInfo');
    const i18nLine = src.split('\n').find(l => /else if \(tabName === 'system-info'\)/.test(l));
    assert.ok(i18nLine, '应能找到 i18n-changed 的 system-info 分支');
    assert.match(i18nLine, /loadSystemInfo\(/, '语言切换时同样需要刷新数据管理页');
    assert.match(i18nLine, /loadWritebackQueue\(/, '语言切换时同样需要刷新回写队列');
});

test('system-setup tab 包含平铺设置行与系统信息', () => {
    const html = fs.readFileSync(path.join(ROOT, 'templates/admin.html'), 'utf8');
    const start = html.indexOf('<div id="tab-system-setup"');
    assert.ok(start > 0, 'admin.html 应有 #tab-system-setup');
    const end = html.indexOf('<div id="tab-system-info"', start);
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

test('ci.system-setup 权限接入菜单与页面显隐', () => {
    const admin = fs.readFileSync(path.join(ROOT, 'public/assets/admin.js'), 'utf8');
    const system = fs.readFileSync(path.join(ROOT, 'public/assets/modules/system.js'), 'utf8');
    assert.match(admin, /hasPermission\('ci\.system-setup'\)/, '菜单显隐需识别 ci.system-setup');
    assert.match(system, /hasPermission\('ci\.system-setup'\)/, '页面区块显隐需识别 ci.system-setup');
});

test('侧栏系统设置位于数据管理下方', () => {
    const html = fs.readFileSync(path.join(ROOT, 'templates/admin.html'), 'utf8');
    const platform = html.indexOf('data-tab="platform-config"');
    const info = html.indexOf('data-tab="system-info"');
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
    assert.match(src, /function cascadeTreeCheck/, '应实现父子权限级联');
    assert.match(src, /export function expandImpliedKeys/, '应实现隐含权限闭包展开');
    assert.doesNotMatch(src, /cascadeTreeCheck\(targetKey/, '隐含权限不应触发目标节点的子树级联');
    assert.match(src, /expandImpliedKeys\(\[sourceKey\], IMPLIED_PERMISSIONS\)\.forEach\(function\(key\) \{[\s\S]*?setPermChecked\(rootContainer, key, true\)/, '勾选时应仅置隐含闭包对象为选中');
    assert.equal((src.match(/cascadeCheck\(/g) || []).length, 4, '勾选入口应统一调用双向级联');
});

test('监测页 Jenkins 与集成服务不可达统一提示 API 不可达', () => {
    const src = fs.readFileSync(path.join(ROOT, 'public/assets/modules/monitor.js'), 'utf8');
    assert.match(src, /s\.ci === 'jenkins'/, '应保留 Jenkins 探测分支');
    assert.match(src, /const statKey = ok \? 'common\.enabled' : \(na \? 'common\.na' : 'monitor\.git_unreachable'\)/, 'Jenkins 不可达应复用 API 不可达文案');
    assert.match(src, /const hKey = hOk \? 'common\.ok' : \(hOkRaw === null \? 'common\.not_configured' : 'monitor\.git_unreachable'\)/, '集成服务不可达应复用 API 不可达文案');
});

test('系统设置页面包屑与显示时区权限', () => {
    const router = fs.readFileSync(path.join(ROOT, 'public/assets/core/router.js'), 'utf8');
    const system = fs.readFileSync(path.join(ROOT, 'public/assets/modules/system.js'), 'utf8');
    const html = fs.readFileSync(path.join(ROOT, 'templates/admin.html'), 'utf8');
    const css = fs.readFileSync(path.join(ROOT, 'public/assets/admin.css'), 'utf8');
    assert.match(router, /'system-setup':\s*\{ title: 'sys\.tab_setup', parent: 'settings-group' \}/, '系统设置面包屑应挂载到设置组');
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
