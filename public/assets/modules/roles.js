/* eslint-disable curly, prefer-arrow-callback, prefer-template, camelcase, no-extra-semi, comma-dangle, keyword-spacing, no-useless-concat */
import { authHeaders, handle401 } from '../core/api.js';
import { esc, escJs, js } from '../core/utils.js';
import { toast, confirmDialog } from '../core/toast.js';
import { getRole } from '../core/auth.js';

let _allPerms = null;
let _permDescMap = {};
let IMPLIED_PERMISSIONS = {};
let PERM_PARENT_MAP = {};
let PERM_CHILDREN_MAP = {};

export function resetPermsCache() {
    _allPerms = null;
    IMPLIED_PERMISSIONS = {};
    PERM_PARENT_MAP = {};
    PERM_CHILDREN_MAP = {};
}

async function loadAllPerms() {
    if (_allPerms) return _allPerms;
    try {
        const res = await fetch('/api/admin/permissions', { headers: authHeaders() });
        if (handle401(res)) return [];
        const data = await res.json();
        if (Array.isArray(data)) _allPerms = data;
        else {
            _allPerms = data.permissions || [];
            const merged = Object.assign({}, data.builtin_implied || {});
            const dbImplied = data.implied || {};
            Object.keys(dbImplied).forEach(function(k) {
                merged[k] = Array.from(new Set((merged[k] || []).concat(dbImplied[k])));
            });
            IMPLIED_PERMISSIONS = merged;
        }
        _permDescMap = {};
        PERM_PARENT_MAP = {};
        PERM_CHILDREN_MAP = {};
        _allPerms.forEach(function(p) {
            _permDescMap[p.perm_key] = p.description || '';
            if (p.parent_key) {
                PERM_PARENT_MAP[p.perm_key] = p.parent_key;
                if (!PERM_CHILDREN_MAP[p.parent_key]) PERM_CHILDREN_MAP[p.parent_key] = [];
                PERM_CHILDREN_MAP[p.parent_key].push(p.perm_key);
            }
        });
        return _allPerms;
    } catch (e) { return []; }
}

function permLabel(key) {
    const tkey = 'role.perm_' + key.replace(/\./g, '_');
    const translated = __.t(tkey);
    if (translated && translated !== tkey) return translated;
    return _permDescMap[key] || key;
}

function setPermChecked(rootContainer, key, checked) {
    const cb = rootContainer.querySelector('input[value="' + key + '"]');
    if (!cb) return;
    cb.checked = checked;
    const label = cb.closest('.perm-check');
    if (label) label.classList.toggle('checked', checked);
}

function collectDescendants(key, childrenMap) {
    const out = [];
    const queue = (childrenMap[key] || []).slice();
    while (queue.length) {
        const cur = queue.shift();
        if (out.indexOf(cur) >= 0) continue;
        out.push(cur);
        (childrenMap[cur] || []).forEach(function(child) { queue.push(child); });
    }
    return out;
}

function collectAncestors(key, parentMap) {
    const out = [];
    let cur = parentMap[key];
    while (cur && out.indexOf(cur) < 0) {
        out.push(cur);
        cur = parentMap[cur];
    }
    return out;
}

/**
 * 判断权限是否仍被其他已选权限支撑：被下级选中或隐含，或被显式选中的上级全选。
 */
function hasPermSupport(key, checkedKeys, autoKeys, parentMap, implied) {
    let supported = false;
    checkedKeys.forEach(function(other) {
        if (supported || other === key) return;
        if (collectAncestors(other, parentMap).indexOf(key) >= 0) { supported = true; return; }
        if (expandImpliedKeys([other], implied).has(key)) { supported = true; return; }
        if (!autoKeys.has(other) && collectAncestors(key, parentMap).indexOf(other) >= 0) supported = true;
    });
    return supported;
}

/**
 * 计算勾选或取消某权限后的选中状态变化，并返回自动选中的权限集合。
 * 勾选：自身与下级选中，上级与隐含权限自动选中；取消：自身与下级取消，并回收不再被支撑的自动权限与空父级。
 *
 * @returns {{ changes: Map<string, boolean>, autoKeys: Set<string> }}
 */
export function computePermCascade(sourceKey, checked, parentMap, childrenMap, implied, currentChecked, currentAuto) {
    const changes = new Map();
    const checkedKeys = new Set(currentChecked || []);
    const autoKeys = new Set(currentAuto || []);
    const mark = function(key, value) {
        changes.set(key, value);
        if (value) checkedKeys.add(key); else checkedKeys.delete(key);
    };
    if (checked) {
        autoKeys.delete(sourceKey);
        mark(sourceKey, true);
        collectDescendants(sourceKey, childrenMap).forEach(function(key) {
            if (!checkedKeys.has(key)) autoKeys.add(key);
            mark(key, true);
        });
        collectAncestors(sourceKey, parentMap).forEach(function(key) {
            if (!checkedKeys.has(key)) autoKeys.add(key);
            mark(key, true);
        });
        expandImpliedKeys([sourceKey], implied).forEach(function(key) {
            if (key === sourceKey) return;
            if (!checkedKeys.has(key)) autoKeys.add(key);
            mark(key, true);
            collectAncestors(key, parentMap).forEach(function(parentKey) {
                if (!checkedKeys.has(parentKey)) autoKeys.add(parentKey);
                mark(parentKey, true);
            });
        });
        return { changes: changes, autoKeys: autoKeys };
    }
    autoKeys.delete(sourceKey);
    mark(sourceKey, false);
    collectDescendants(sourceKey, childrenMap).forEach(function(key) {
        autoKeys.delete(key);
        mark(key, false);
    });
    let changed = true;
    while (changed) {
        changed = false;
        Array.from(autoKeys).forEach(function(key) {
            if (!checkedKeys.has(key)) { autoKeys.delete(key); return; }
            if (!hasPermSupport(key, checkedKeys, autoKeys, parentMap, implied)) {
                autoKeys.delete(key);
                mark(key, false);
                changed = true;
            }
        });
        const removed = Array.from(changes.keys()).filter(function(key) { return changes.get(key) === false; });
        removed.forEach(function(key) {
            collectAncestors(key, parentMap).forEach(function(parentKey) {
                const children = childrenMap[parentKey] || [];
                if (children.length === 0 || changes.get(parentKey) === false) return;
                const anyChild = children.some(function(child) { return checkedKeys.has(child); });
                if (!anyChild && checkedKeys.has(parentKey)) {
                    autoKeys.delete(parentKey);
                    mark(parentKey, false);
                    changed = true;
                }
            });
        });
    }
    return { changes: changes, autoKeys: autoKeys };
}

/**
 * 展开权限隐含闭包：返回起始键与全部可传递到达的隐含目标。
 */
export function expandImpliedKeys(keys, implied) {
    const seen = new Set();
    const queue = Array.from(keys);
    while (queue.length) {
        const key = queue.shift();
        if (seen.has(key)) continue;
        seen.add(key);
        (implied[key] || []).forEach(function(target) {
            if (!seen.has(target)) queue.push(target);
        });
    }
    return seen;
}

const HIDDEN_PERM_KEYS = ['ci.system-setup'];

/**
 * 计算由角色已持有但表单不可见的权限所推导出的权限键集合。
 */
export function computeLockedPermKeys(selected, hiddenKeys, parentMap, implied) {
    const locked = new Set();
    (selected || []).forEach(function(key) {
        if ((hiddenKeys || []).indexOf(key) < 0) return;
        expandImpliedKeys([key], implied).forEach(function(target) {
            if (target !== key) locked.add(target);
        });
        collectAncestors(key, parentMap).forEach(function(parent) { locked.add(parent); });
    });
    return locked;
}

function readCheckedKeys(rootContainer) {
    const keys = new Set();
    rootContainer.querySelectorAll('input[type="checkbox"]').forEach(function(cb) {
        if (cb.checked) keys.add(cb.value);
    });
    return keys;
}

function cascadeCheck(sourceKey, checked, rootContainer) {
    const result = computePermCascade(
        sourceKey,
        checked,
        PERM_PARENT_MAP,
        PERM_CHILDREN_MAP,
        IMPLIED_PERMISSIONS,
        readCheckedKeys(rootContainer),
        rootContainer._permAutoKeys || new Set()
    );
    const rendered = new Set();
    rootContainer.querySelectorAll('input[type="checkbox"]').forEach(function(cb) { rendered.add(cb.value); });
    Array.from(result.autoKeys).forEach(function(key) { if (!rendered.has(key)) result.autoKeys.delete(key); });
    rootContainer._permAutoKeys = result.autoKeys;
    const lockedKeys = rootContainer._permLockedKeys || new Set();
    result.changes.forEach(function(value, key) {
        if (lockedKeys.has(key)) return;
        setPermChecked(rootContainer, key, value);
    });
}

function groupPermissions(allPerms) {
    const ciTop = [], ciChildMap = {}, cdTop = [], cdChildMap = {};
    allPerms.forEach(function(p) {
        const k = p.perm_key;
        if (k.indexOf('ci.') === 0) {
            if (p.parent_key) { if (!ciChildMap[p.parent_key]) ciChildMap[p.parent_key] = []; ciChildMap[p.parent_key].push(k); }
            else ciTop.push(k);
        } else if (k.indexOf('cd.') === 0) {
            if (p.parent_key) { if (!cdChildMap[p.parent_key]) cdChildMap[p.parent_key] = []; cdChildMap[p.parent_key].push(k); }
            else cdTop.push(k);
        }
    });
    const ciSubs = [];
    for (const pk in ciChildMap) ciSubs.push({ id: pk, label: permLabel(pk), perms: ciChildMap[pk] });
    const cdSubs = [];
    for (const pk in cdChildMap) cdSubs.push({ id: pk, label: permLabel(pk), perms: cdChildMap[pk] });
    return [
        { id: 'ci', label: __.t('role.perm_ci_group'), perms: ciTop, subGroups: ciSubs },
        { id: 'cd', label: __.t('role.perm_cd_group'), perms: cdTop, subGroups: cdSubs }
    ];
}

function getAllCiKeys(allPerms) { return allPerms.filter(p => p.perm_key.indexOf('ci.') === 0).map(p => p.perm_key); }
function getAllCdKeys(allPerms) { return allPerms.filter(p => p.perm_key.indexOf('cd.') === 0).map(p => p.perm_key); }

function permTags(allPerms, userPerms) {
    let html = '';
    allPerms.forEach(function(p) {
        const has = userPerms.indexOf(p) >= 0;
        html += '<span class="perm-tag' + (has ? ' on' : '') + '">' + esc(permLabel(p)) + '</span>';
    });
    return '<div class="perm-list">' + html + '</div>';
}

export function togglePermGroup(containerId, btn) {
    const container = document.getElementById(containerId);
    const rootContainer = document.getElementById('perm-groups');
    const cbs = container.querySelectorAll('input[type="checkbox"]:not(:disabled)');
    const allChecked = cbs.length > 0 && Array.from(cbs).every(cb => cb.checked);
    const target = !allChecked;
    cbs.forEach(function(cb) {
        cb.checked = target;
        cascadeCheck(cb.value, target, rootContainer || container);
    });
    container.querySelectorAll('.perm-check').forEach(el => el.classList.toggle('checked', target));
    if (rootContainer) {
        rootContainer.querySelectorAll('.perm-check input').forEach(function(cb) {
            const label = cb.closest('.perm-check');
            if (label) label.classList.toggle('checked', cb.checked);
        });
    }
    btn.textContent = target ? __.t('role.deselect_all') : __.t('role.select_all');
}

export async function loadRoleList() {
    const tbody = document.getElementById('role-tbody');
    tbody.innerHTML = '<tr><td colspan="6" style="text-align:center;color:var(--text-muted);">' + __.t('common.loading') + '</td></tr>';
    try {
        const [rolesRes, perms] = await Promise.all([
            fetch('/api/admin/roles', { headers: authHeaders() }),
            loadAllPerms()
        ]);
        if (handle401(rolesRes)) return;
        const roles = await rolesRes.json();
        if (!roles || roles.length === 0) {
            tbody.innerHTML = '<tr><td colspan="6" style="text-align:center;color:var(--text-muted);">' + __.t('role.no_roles') + '</td></tr>';
            return;
        }
        const ciKeys = getAllCiKeys(perms);
        const cdKeys = getAllCdKeys(perms);
        let html = '';
        roles.forEach(function(r) {
            const rPerms = r.permissions || [];
            const typeBadge = r.is_system
                ? '<span class="badge badge-sys">' + __.t('role.system_role') + '</span>'
                : '<span class="badge badge-cus">' + __.t('role.custom_role') + '</span>';
            let actions;
            if (r.is_system) {
                actions = '<span style="color:var(--text-muted);font-size:12px;" title="' + __.t('role.sys_cannot_edit') + '">' + __.t('role.locked') + '</span>';
            } else {
                actions = '<button class="btn btn-sm btn-edit" onclick="showRoleForm(' + r.id + ',\'' + escJs(esc(r.name)) + '\',\'' + escJs(esc(r.description||'')) + '\',' + js(rPerms) + ')" title="' + esc(__.t('common.edit')) + '">✏️</button> '
                    + '<button class="btn btn-sm btn-del" onclick="deleteRole(' + r.id + ',\'' + escJs(esc(r.name)) + '\')" title="' + esc(__.t('common.delete')) + '">🗑</button>';
            }
            const roleKey = 'user.role_' + r.name;
            const i18nName = __.t(roleKey);
            const displayName = (i18nName && i18nName !== roleKey) ? i18nName : (r.description || r.name);
            html += '<tr>'
                + '<td class="mono">' + esc(r.name) + '</td>'
                + '<td>' + esc(displayName) + '</td>'
                + '<td>' + typeBadge + '</td>'
                + '<td class="perm-col-ci">' + permTags(ciKeys, rPerms) + '</td>'
                + '<td class="perm-col-cd">' + permTags(cdKeys, rPerms) + '</td>'
                + '<td>' + actions + '</td>'
                + '</tr>';
        });
        tbody.innerHTML = html;
    } catch (e) {
        tbody.innerHTML = '<tr><td colspan="6" style="text-align:center;color:#ef4444;">' + __.t('js.network_error') + '</td></tr>';
    }
}

export async function showRoleForm(id, name, desc, perms) {
    const isEdit = !!id;
    document.getElementById('role-form').style.display = 'block';
    document.getElementById('edit-role-id').value = id || '';
    document.getElementById('role-name').value = name || '';
    document.getElementById('role-name').disabled = isEdit;
    document.getElementById('role-desc').value = desc || '';
    document.getElementById('role-form-title').textContent = isEdit ? __.t('role.edit_role') + ': ' + name : __.t('role.add_role');
    document.getElementById('role-msg').textContent = '';

    const selected = perms || [];
    let allPerms;
    try { allPerms = await loadAllPerms(); } catch (e) {
        document.getElementById('role-msg').textContent = __.t('js.network_error') + ': ' + (e.message || '');
        document.getElementById('role-msg').style.color = '#ef4444';
        return;
    }
    const visiblePerms = allPerms.filter(function(p) {
        return getRole() === 'super_admin' || p.perm_key !== 'ci.system-setup';
    });
    const lockedKeys = getRole() === 'super_admin'
        ? new Set()
        : computeLockedPermKeys(selected, HIDDEN_PERM_KEYS, PERM_PARENT_MAP, IMPLIED_PERMISSIONS);
    const renderPerm = function(key, extraClass) {
        const chk = selected.indexOf(key) >= 0;
        const locked = lockedKeys.has(key);
        const on = chk || locked;
        return '<label class="perm-check' + extraClass + (on ? ' checked' : '') + (locked ? ' locked' : '') + '">'
            + '<input type="checkbox" value="' + esc(key) + '"' + (on ? ' checked' : '') + (locked ? ' disabled' : '') + '>'
            + esc(permLabel(key))
            + (locked ? '<span class="perm-lock-hint">' + esc(__.t('role.perm_locked_by_super_admin')) + '</span>' : '')
            + '</label>';
    };
    const groups = groupPermissions(visiblePerms);
    const container = document.getElementById('perm-groups');
    let html = '';
    groups.forEach(function(g) {
        html += '<div class="perm-sect">';
        html += '<div class="perm-sect-hd"><span>' + esc(g.label) + '</span><a href="javascript:void(0)" onclick="togglePermGroup(\'' + g.id + '-perms\',this)" data-i18n="role.select_all">' + __.t('role.select_all') + '</a></div>';
        html += '<div class="perm-sect-body" id="' + g.id + '-perms">';
        g.perms.forEach(function(key) {
            html += renderPerm(key, '');
        });
        g.subGroups.forEach(function(sg) {
            html += '<div class="perm-sub">';
            html += '<div class="perm-sub-hd">▸ ' + esc(sg.label) + '</div>';
            html += '<div class="perm-sub-body">';
            sg.perms.forEach(function(key) {
                html += renderPerm(key, ' perm-check-sub');
            });
            html += '</div></div>';
        });
        html += '</div></div>';
    });
    container.innerHTML = html;
    container._permAutoKeys = new Set();
    container._permLockedKeys = lockedKeys;

    container.querySelectorAll('.perm-check').forEach(function(el) {
        el.addEventListener('click', function(e) {
            if (e.target.tagName === 'INPUT') return;
            e.preventDefault();
            const cb = this.querySelector('input');
            if (!cb || cb.disabled) return;
            cb.checked = !cb.checked;
            this.classList.toggle('checked', cb.checked);
            cascadeCheck(cb.value, cb.checked, container);
        });
    });
    container.querySelectorAll('.perm-check input').forEach(function(cb) {
        cb.addEventListener('change', function() {
            const label = this.closest('.perm-check');
            if (label) label.classList.toggle('checked', this.checked);
            cascadeCheck(this.value, this.checked, container);
        });
    });
}

export function hideRoleForm() {
    document.getElementById('role-form').style.display = 'none';
    document.getElementById('edit-role-id').value = '';
    document.getElementById('role-name').disabled = false;
    document.getElementById('role-msg').textContent = '';
}

export async function submitRoleForm(e) {
    e.preventDefault();
    const id = document.getElementById('edit-role-id').value;
    const isEdit = !!id;
    const name = document.getElementById('role-name').value.trim();
    const desc = document.getElementById('role-desc').value.trim();
    const cbs = document.querySelectorAll('#perm-groups input:checked');
    const perms = Array.from(cbs).map(cb => cb.value);
    const msg = document.getElementById('role-msg');

    if (!name) { msg.textContent = __.t('role.name_required'); msg.style.color = '#ef4444'; return; }

    const saveBtn = document.querySelector('#role-form button[type="submit"]');
    if (saveBtn) saveBtn.disabled = true;

    try {
        const url = isEdit ? '/api/admin/roles/' + id : '/api/admin/roles';
        const method = isEdit ? 'PUT' : 'POST';
        const body = { name: name, permissions: perms };
        if (desc) body.description = desc;
        const res = await fetch(url, { method, headers: Object.assign({}, authHeaders(), {'Content-Type':'application/json'}), body: JSON.stringify(body) });
        if (handle401(res)) { if (saveBtn) saveBtn.disabled = false; return; }
        const data = await res.json();
        if (res.ok) {
            hideRoleForm();
            await loadRoleList();
            toast(__.apiError(data) || __.t('common.success'), true);
        } else {
            msg.textContent = __.apiError(data) || __.t('js.operation_failed');
            msg.style.color = '#ef4444';
        }
    } catch (e) {
        msg.textContent = __.t('js.network_error') + ': ' + e.message;
        msg.style.color = '#ef4444';
    }
    if (saveBtn) saveBtn.disabled = false;
}

export async function deleteRole(id, name) {
    if (!await confirmDialog({ title: '🗑️ ' + __.t('role.delete_confirm'), message: name || '', note: __.t('role.delete_confirm'), confirmText: __.t('common.confirm') })) return;
    try {
        const res = await fetch('/api/admin/roles/' + id, { method: 'DELETE', headers: authHeaders() });
        if (handle401(res)) return;
        if (res.ok) {
            await loadRoleList();
            toast(__.t('role.deleted'), true);
        } else {
            const data = await res.json();
            toast(__.apiError(data) || __.t('js.operation_failed'), false);
        }
    } catch (e) { toast(__.t('js.network_error') + ': ' + e.message, false); }
}