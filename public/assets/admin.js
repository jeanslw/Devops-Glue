/* eslint-disable curly, prefer-arrow-callback, prefer-template, camelcase, no-extra-semi, comma-dangle, keyword-spacing, no-useless-concat */
import './core/theme.js';
import { toggleTheme } from './core/theme.js';
import {
    doLogout, setTopUser, toggleTopMenu, refreshPermissions, setSession,
    hasPermission, getRole, mustChangeRequired
} from './core/auth.js';
import { toast, confirmDialog, resolveConfirm } from './core/toast.js';
import { resolveTab } from './core/router.js';
import { renderBreadcrumb } from './breadcrumb.js';

import { loadMonitor } from './modules/monitor.js';
import {
    loadMaps, onFilterChange, switchMapView, showForm, hideForm, submitForm,
    editMap, activateMap, deleteMap, doDiscover, copyPipelineIds, updateDiscoverButton,
    getMapView, getMapPage, setMapPage, getMapTotalPages, setMapTotalPages
} from './modules/mapping.js';
import { loadTopology, renderTopology, getTopoPage, setTopoPage, getTopoTotalPages } from './modules/topology.js';
import { loadSecurityChecks, secOnFilterChange, getSecPage, getSecTotalPages, secSetPage } from './modules/security.js';
import { loadVersions, saveVersions } from './modules/versions.js';
import {
    loadSettings, onCustomPushToggle, onStaleTagCleanupToggle,
    onBackfillTagToggle, onTagLogKeywordChange, renderBuildModeSummary,
    runStaleTagCleanup, runTagBackfill, saveApiLogSettings, onApiLogRetainChange, onApiLogCleanupToggle
} from './modules/mode.js';
import {
    loadPullProjects, loadPullRecords, openPullLog, pullShowLog, closePullLog,
    loadPushRecords, startPullAutoRefresh, stopPullAutoRefresh,
    applyBuildRecordsMenuVisibility, resolvePullTag, reparsePullTag,
    getPullPage, setPullPage, getPushPage, getPushTotalPages, setPushPage
} from './modules/records.js';
import {
    loadUsers, toggleUserStatus, showUserForm, showUserEditForm, hideUserForm,
    submitUserForm, deleteUser, modifyUserPassword, closePasswordModal,
    submitPasswordChange, changePassword, clearLoginLocks
} from './modules/users.js';
import {
    loadRoleList, showRoleForm, hideRoleForm, submitRoleForm, deleteRole, togglePermGroup
} from './modules/roles.js';
import {
    loadPermList, deletePermission, registerPermission,
    loadImpliedRules, showImpliedForm, hideImpliedForm, submitImpliedForm, deleteImpliedRule
} from './modules/permissions.js';
import {
    loadApiTokens, showApiTokenForm, hideApiTokenForm, refreshApiTokenView,
    submitApiTokenForm, copyApiToken, revokeApiToken, deleteApiToken,
    showApiTokenScopeForm, hideApiTokenScopeForm, submitApiTokenScopeForm
} from './modules/apiTokens.js';
import { loadOperationLogs, resetOperationLogs } from './modules/oplog.js';
import { loadDeployLogs, resetDeployLogs } from './modules/deploylog.js';
import { loadApiAccessLogs, resetApiAccessLogs } from './modules/apiaccesslog.js';
import { loadSystemInfo, doMigrate, doBackup, loadPlatformConfig, loadSystemSetup, toggleSysTables, toggleSysBackups, loadIntegratedServices, enableIntegratedService, disableIntegratedService, onIntegratedServiceToggle, copyIntegratedToken, hideIntegratedTokenBox, loadWritebackQueue, retryWritebackDead, filterWritebackStatus } from './modules/system.js';
import { loadOidcConfig, saveOidcConfig, onOidcAddClient, onOidcClientDelete, toggleOidcCard } from './modules/oidc.js';
import { loadPlatformConnections, savePlatformConnections, onPlatformDelete, togglePlatformRow } from './modules/platforms.js';

const LOGIN_API = '/api/admin/login';

// ═══════════ 菜单显隐 ═══════════
function applyRoleMenuVisibility() {
    const group = document.getElementById('menu-group-users');
    const listItem = document.querySelector('.submenu .menu-item[data-tab="users"]');
    const rolesItem = document.querySelector('.submenu .menu-item[data-tab="roles"]');
    const passwordItem = document.querySelector('.submenu .menu-item[data-tab="password"]');
    const forcePwd = mustChangeRequired();
    if (listItem) listItem.style.display = hasPermission('ci.users.list') ? '' : 'none';
    if (rolesItem) rolesItem.style.display = hasPermission('ci.users.manage_admin') ? '' : 'none';
    if (passwordItem) passwordItem.style.display = (hasPermission('ci.users.password') || forcePwd) ? '' : 'none';
    const showGroup = hasPermission('ci.users.list') || hasPermission('ci.users.manage_admin') || hasPermission('ci.users.password') || forcePwd;
    if (group) group.style.display = showGroup ? '' : 'none';
}
function applyPermMenuVisibility() {
    const group = document.getElementById('menu-group-perms');
    const listItem = document.querySelector('#menu-group-perms .submenu .menu-item[data-tab="perm-list"]');
    const registerItem = document.querySelector('#menu-group-perms .submenu .menu-item[data-tab="perm-register"]');
    const rulesItem = document.querySelector('#menu-group-perms .submenu .menu-item[data-tab="implied-rules"]');
    const listOk = hasPermission('ci.permissions.list');
    const registerOk = hasPermission('ci.permissions.register');
    const rulesOk = hasPermission('ci.permissions.rules');
    if (listItem) listItem.style.display = listOk ? '' : 'none';
    if (registerItem) registerItem.style.display = registerOk ? '' : 'none';
    if (rulesItem) rulesItem.style.display = rulesOk ? '' : 'none';
    const showGroup = listOk || registerOk || rulesOk;
    if (group) group.style.display = showGroup ? '' : 'none';
}
function applyApiTokenMenuVisibility() {
    const item = document.getElementById('menu-api-tokens');
    if (item) item.style.display = (getRole() === 'super_admin') ? '' : 'none';
}
function applyOperationLogMenuVisibility() {
    const group = document.getElementById('menu-group-logs');
    const opItem = document.querySelector('#menu-group-logs .submenu .menu-item[data-tab="operation-logs"]');
    const depItem = document.querySelector('#menu-group-logs .submenu .menu-item[data-tab="deploy-logs"]');
    const apiItem = document.querySelector('#menu-group-logs .submenu .menu-item[data-tab="api-access-logs"]');
    if (opItem) opItem.style.display = hasPermission('ci.operation-logs') ? '' : 'none';
    if (depItem) depItem.style.display = hasPermission('ci.deploy-logs') ? '' : 'none';
    if (apiItem) apiItem.style.display = hasPermission('ci.api-logs') ? '' : 'none';
    const showGroup = hasPermission('ci.operation-logs') || hasPermission('ci.deploy-logs') || hasPermission('ci.api-logs');
    if (group) group.style.display = showGroup ? '' : 'none';
}
function applySystemInfoMenuVisibility() {
    const group = document.getElementById('menu-group-system-configure');
    const platformItem = document.querySelector('#menu-group-system-configure .submenu .menu-item[data-tab="platform-config"]');
    const setupItem = document.querySelector('#menu-group-system-configure .submenu .menu-item[data-tab="system-setup"]');
    const systemItem = document.querySelector('#menu-group-system-configure .submenu .menu-item[data-tab="data-config"]');
    const platformOk = hasPermission('ci.platform-config');
    const systemOk = hasPermission('ci.system');
    const setupOk = hasPermission('ci.system-setup');
    if (platformItem) platformItem.style.display = platformOk ? '' : 'none';
    if (setupItem) setupItem.style.display = (platformOk || systemOk || setupOk) ? '' : 'none';
    if (systemItem) systemItem.style.display = systemOk ? '' : 'none';
    if (group) group.style.display = (platformOk || systemOk || setupOk) ? '' : 'none';
}

function applyMenuDivVisibility() {
    const sidebar = document.querySelector('.sidebar');
    if (!sidebar) return;
    Array.from(sidebar.querySelectorAll(':scope > .menu-div')).forEach(function(div) {
        let node = div.nextElementSibling, visible = false;
        while (node && !node.classList.contains('menu-div')) {
            if ((node.classList.contains('menu-item') || node.classList.contains('menu-group'))
                && getComputedStyle(node).display !== 'none') { visible = true; break; }
            node = node.nextElementSibling;
        }
        div.style.display = visible ? '' : 'none';
    });
}

function applyAllMenuVisibility() {
    applyRoleMenuVisibility();
    applyPermMenuVisibility();
    applyApiTokenMenuVisibility();
    applyOperationLogMenuVisibility();
    applySystemInfoMenuVisibility();
    // 构建记录组也需在首屏就定好显隐：它初始 display:none，若只等 loadSettings()
    // 异步返回才显示，刷新时会出现分割线/菜单项跳动。currentCpEnabled 初始 false，
    // loadSettings 加载后会再调用一次更新。
    applyBuildRecordsMenuVisibility();
    applyMenuDivVisibility();
}

// ═══════════ 登录 / 登出 / 导航 ═══════════
async function doLogin() {
    const user = document.getElementById('login-user').value.trim();
    const pass = document.getElementById('login-pass').value;
    const errEl = document.getElementById('login-err');
    errEl.style.display = 'none';
    if (!user || !pass) { errEl.textContent = __.t('auth.please_enter_credentials'); errEl.style.display = 'block'; return; }
    try {
        const res = await fetch(LOGIN_API, { method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({username:user,password:pass}) });
        const data = await res.json();
        if (res.ok && data.token) {
            setSession(data);
            await refreshPermissions();
            applyAllMenuVisibility();
            document.getElementById('login-page').style.display = 'none';
            document.getElementById('app-page').style.display = 'block';
            // 恢复登出时临时移除的暗色主题（doLogout 为了登录框浅色而移除）
            const savedTheme = localStorage.getItem('theme') || 'light';
            document.documentElement.setAttribute('data-theme', savedTheme);
            setTopUser();
            doSwitch(data.must_change_password ? 'password' : resolveTab());
            loadSettings();
        } else {
            errEl.textContent = __.apiError(data) || __.t('js.login_failed');
            errEl.style.display = 'block';
        }
    } catch(e) {
        errEl.textContent = __.t('js.network_error') + ': ' + e.message;
        errEl.style.display = 'block';
    }
}

function goToDocs() {
    // 新窗口打开文档，后台标签页保持在原页。
    // 必须用 window.open 而非 target="_blank" rel="noopener"：/api/docs 的登录态由同源
    // sessionStorage 承载（swagger.html 读 admin_token），no-opener 的新标签页不会克隆
    // sessionStorage，会误弹登录框要求重新登录。同源 window.open 创建时会克隆一份。
    // 打开后立即切断 opener，避免新页通过 window.opener 反向操作后台（tabnabbing）。
    const win = window.open('/api/docs', '_blank');
    if (!win) { location.href = '/api/docs'; return; } // 弹窗被拦截时退回当前窗口，链接仍可用
    win.opener = null;
}

function toggleSidebar() {
    const sb = document.querySelector('.sidebar');
    const ov = document.getElementById('sidebar-overlay');
    if (!sb) return;
    const open = !sb.classList.contains('open');
    sb.classList.toggle('open', open);
    if (ov) ov.classList.toggle('show', open);
}

function toggleUserMenu() { document.getElementById('menu-group-users')?.classList.toggle('expanded'); }
function togglePermMenu() { document.getElementById('menu-group-perms')?.classList.toggle('expanded'); }
function toggleBuildRecordsMenu() { document.getElementById('menu-group-build-records')?.classList.toggle('expanded'); }
function toggleLogMenu() { document.getElementById('menu-group-logs')?.classList.toggle('expanded'); }
function toggleSystemConfigureMenu() { document.getElementById('menu-group-system-configure')?.classList.toggle('expanded'); }

const TAB_LIST = ['monitor','mapping','security','versions','mode','pull-records','push-records','users','roles','password','perm-list','perm-register','implied-rules','api-tokens','operation-logs','deploy-logs','api-access-logs','platform-config','system-setup','data-config'];

function doSwitch(name) {
    // hash 可被手工改成 #/任意值：不在白名单时回退到首个 tab，避免主区全空白
    if (!TAB_LIST.includes(name)) name = 'monitor';
    stopPullAutoRefresh();
    document.querySelectorAll('.sidebar .menu-item').forEach(el => el.classList.remove('active'));
    const mi = document.querySelector('.menu-item[data-tab="' + name + '"]');
    if (mi) {
        mi.classList.add('active');
        const group = mi.closest('.menu-group');
        if (group && !mi.classList.contains('menu-group-title')) group.classList.add('expanded');
    }
    TAB_LIST.forEach(t => {
        const tabEl = document.getElementById('tab-' + t);
        if (tabEl) tabEl.style.display = name === t ? 'block' : 'none';
    });

    renderBreadcrumb(name);

    if (name === 'monitor') loadMonitor();
    if (name === 'mapping') { if (getMapView() === 'topology') loadTopology(); else loadMaps(); updateDiscoverButton(); }
    if (name === 'security') loadSecurityChecks();
    if (name === 'versions') loadVersions();
    if (name === 'mode') loadSettings();
    if (name === 'pull-records') { loadPullProjects(); startPullAutoRefresh(); }
    if (name === 'push-records') loadPushRecords();
    if (name === 'users') loadUsers();
    if (name === 'roles') loadRoleList();
    if (name === 'perm-list') loadPermList();
    if (name === 'implied-rules') loadImpliedRules();
    // 集成服务面板已并入本页（Token 列表上方）：一并刷新，避免状态陈旧
    if (name === 'api-tokens') { loadApiTokens(); loadIntegratedServices(); }
    if (name === 'operation-logs') loadOperationLogs(1);
    if (name === 'deploy-logs') loadDeployLogs(1);
    if (name === 'api-access-logs') loadApiAccessLogs(1);
    if (name === 'platform-config') loadPlatformConfig();
    if (name === 'system-setup') loadSystemSetup();
    if (name === 'data-config') { loadSystemInfo(); loadWritebackQueue(1); }

    const sb = document.querySelector('.sidebar');
    if (sb && sb.classList.contains('open')) toggleSidebar();
}

function navigate(name) {
    const target = '#/' + name;
    if (location.hash === target) doSwitch(name);
    else location.hash = target;
}
function switchTab(name) { navigate(name); }
function enforceMustChange(tab) {
    // 后端强制首次改密（must_change_password=1）时仅放行改密/登出，其余 API 全拒；
    // 前端同步把用户钉在「修改密码」页，避免切走后找不到入口（非 super_admin 没有 ci.users.password，
    // 菜单项会被权限藏掉，导致彻底锁死无法改密）。
    if (mustChangeRequired() && tab !== 'password') return 'password';
    return tab;
}
window.addEventListener('hashchange', () => doSwitch(enforceMustChange(resolveTab())));

// ═══════════ 语言切换 ═══════════
document.addEventListener('i18n-changed', function() {
    const sel = document.getElementById('lang-select');
    if (sel) sel.value = __.lang;
    const selLogin = document.getElementById('lang-select-login');
    if (selLogin) selLogin.value = __.lang;

    const activeTab = document.querySelector('.sidebar .menu-item.active');
    if (activeTab) {
        const tabName = activeTab.getAttribute('data-tab');
        if (tabName === 'mapping') { if (getMapView() === 'topology') loadTopology(); else loadMaps(); }
        else if (tabName === 'security') loadSecurityChecks();
        else if (tabName === 'versions') loadVersions();
        else if (tabName === 'mode') loadSettings();
        else if (tabName === 'roles') loadRoleList();
        else if (tabName === 'api-tokens') refreshApiTokenView();
        else if (tabName === 'platform-config') loadPlatformConfig();
        else if (tabName === 'system-setup') loadSystemSetup();
        else if (tabName === 'data-config') { loadSystemInfo(); loadWritebackQueue(1); }
    }
    renderBreadcrumb(resolveTab());
});

// ═══════════ 全局挂载（inline onclick 兼容）═══════════
Object.assign(window, {
    doLogin, doLogout, goToDocs, toggleSidebar, toggleTopMenu, toggleTheme,
    toggleUserMenu, togglePermMenu, toggleBuildRecordsMenu, toggleSystemConfigureMenu, toggleLogMenu,
    switchTab, resolveConfirm, toast, confirmDialog, applyMenuDivVisibility,
    loadMaps, onFilterChange, switchMapView, showForm, hideForm, submitForm, editMap, activateMap, deleteMap, doDiscover, copyPipelineIds,
    loadTopology, renderTopology,
    loadSecurityChecks, secOnFilterChange, secSetPage, getSecPage, getSecTotalPages,
    loadVersions, saveVersions,
    loadSettings, onCustomPushToggle, onStaleTagCleanupToggle, onBackfillTagToggle, onTagLogKeywordChange,
    runStaleTagCleanup, runTagBackfill, saveApiLogSettings, onApiLogRetainChange, onApiLogCleanupToggle,
    loadPullProjects, loadPullRecords, openPullLog, pullShowLog, closePullLog, loadPushRecords,
    applyBuildRecordsMenuVisibility, resolvePullTag, reparsePullTag,
    loadUsers, toggleUserStatus, showUserForm, showUserEditForm, hideUserForm, submitUserForm, deleteUser, modifyUserPassword, closePasswordModal, submitPasswordChange, changePassword, clearLoginLocks,
    loadRoleList, showRoleForm, hideRoleForm, submitRoleForm, deleteRole, togglePermGroup,
    loadPermList, deletePermission, registerPermission, loadImpliedRules, showImpliedForm, hideImpliedForm, submitImpliedForm, deleteImpliedRule,
    loadApiTokens, showApiTokenForm, hideApiTokenForm, submitApiTokenForm, copyApiToken, revokeApiToken, deleteApiToken,
    showApiTokenScopeForm, hideApiTokenScopeForm, submitApiTokenScopeForm,
    loadOperationLogs, resetOperationLogs, loadDeployLogs, resetDeployLogs,
    loadApiAccessLogs, resetApiAccessLogs,
    loadSystemInfo, doMigrate, doBackup, loadPlatformConfig, loadSystemSetup, toggleSysTables, toggleSysBackups,
    loadIntegratedServices, enableIntegratedService, disableIntegratedService, onIntegratedServiceToggle, copyIntegratedToken, hideIntegratedTokenBox,
    loadWritebackQueue, retryWritebackDead, filterWritebackStatus,
    loadOidcConfig, saveOidcConfig, onOidcAddClient, onOidcClientDelete, toggleOidcCard,
    loadPlatformConnections, savePlatformConnections, onPlatformDelete, togglePlatformRow,
    // 分页 / 视图
    getMapView, getMapPage, setMapPage, getMapTotalPages, setMapTotalPages,
    getTopoPage, setTopoPage, getTopoTotalPages,
    getPullPage, setPullPage, getPushPage, getPushTotalPages, setPushPage,
    renderBuildModeSummary,
});

// ═══════════ 启动 ═══════════
(function initLang() {
    let urlLang = new URLSearchParams(location.search).get('lang');
    if (urlLang === 'zh' || urlLang === 'zh_CN' || urlLang === 'zh-CN') urlLang = 'zh-CN';
    else if (urlLang === 'en') urlLang = 'en';
    else urlLang = null;
    if (urlLang) localStorage.setItem('dg_lang', urlLang);
    __.init(urlLang);
})();

document.addEventListener('DOMContentLoaded', function() {
    const sel = document.getElementById('lang-select');
    if (sel) sel.value = __.lang;
    const selLogin = document.getElementById('lang-select-login');
    if (selLogin) selLogin.value = __.lang;
});

(async function bootstrap() {
    if (!sessionStorage.getItem('admin_token')) {
        document.getElementById('login-page').style.display = 'flex';
        document.getElementById('app-page').style.display = 'none';
        return;
    }
    document.getElementById('login-page').style.display = 'none';
    document.getElementById('app-page').style.display = 'block';
    setTopUser();
    await refreshPermissions();
    applyAllMenuVisibility();
    doSwitch(enforceMustChange(resolveTab()));
    loadSettings();
})();