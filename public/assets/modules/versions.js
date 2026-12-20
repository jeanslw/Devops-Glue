/* eslint-disable curly, prefer-arrow-callback, prefer-template, camelcase, no-extra-semi, comma-dangle, keyword-spacing, no-useless-concat */
import { authHeaders, handle401 } from '../core/api.js';
import { esc } from '../core/utils.js';
import { toast } from '../core/toast.js';

const VERSIONS_API = '/api/admin/platform_versions';
const VER_INFO = {
    gitlab: {label:'GitLab', desc: function(){return __.t('platform.gitlab_desc');}},
    gitee:  {label:'Gitee',  desc: function(){return __.t('platform.gitee_desc');}},
    github: {label:'GitHub', desc: function(){return __.t('platform.github_desc');}},
    gitea:  {label:'Gitea',  desc: function(){return __.t('platform.gitea_desc');}},
    harbor: {label:'Harbor', desc: function(){return __.t('platform.harbor_desc');}},
};
let currentVersions = {};

export async function loadVersions() {
    document.getElementById('ver-loading').style.display = 'block';
    document.getElementById('ver-table-wrap').style.display = 'none';

    // 列表（配置态，毫秒级）+ 版本探测（慢）并发：探测结果后台补齐，避免平台不可达时整页卡住
    const listReq  = fetch(VERSIONS_API, { headers: authHeaders() });
    const probeReq = fetch(VERSIONS_API + '/probe', { headers: authHeaders() });

    try {
        const res = await listReq;
        if (handle401(res)) return;
        const data = await res.json();
        const raw = data.versions || {};
        currentVersions = {};
        Object.entries(raw).forEach(([k, v]) => {
            currentVersions[k] = typeof v === 'object' ? v : {value: v, source: 'unknown'};
        });
        document.getElementById('ver-loading').style.display = 'none';
        document.getElementById('ver-table-wrap').style.display = 'block';
        const tbody = document.getElementById('ver-tbody');
        const registryType = getRegistryType();
        tbody.innerHTML = Object.entries(VER_INFO).map(([key, info]) => {
            const entry = currentVersions[key] || {value: '', source: 'default'};
            const val = entry.value || '';
            const src = entry.source;
            const defVer = getDefaultVer(key);
            const isDefault = val === defVer || val === '';

            let srcBadge;
            if (src === 'config')  srcBadge = '<span class="badge" style="background:var(--bd-err);color:var(--bd-err-fg);">' + __.t('js.version_source_config') + '</span>';
            else if (src === 'json') srcBadge = '<span class="badge" style="background:var(--bd-info);color:var(--bd-info-fg);">' + __.t('js.version_source_admin') + '</span>';
            else srcBadge = '<span class="badge" style="background:var(--bd-default);color:var(--bd-default-fg);">' + __.t('js.version_source_default') + '</span>';

            const readonly = src === 'config';
            const displayVal = readonly ? val : (isDefault ? '' : val);
            const ph = readonly ? val : defVer;
            const inputStyle = readonly
                ? 'width:120px;padding:6px 10px;background:var(--surface-2);color:var(--text-muted);cursor:not-allowed;'
                : (isDefault ? 'width:120px;padding:6px 10px;' : 'width:120px;padding:6px 10px;border-color:#f59e0b;background:var(--bd-warn);');

            const isPlainRegistry = key === 'harbor' && registryType === 'registry';
            const label = isPlainRegistry ? __.t('platform.registry_label') : info.label;
            const desc = isPlainRegistry ? __.t('platform.registry_desc') : info.desc();

            return `<tr>
                <td><strong>${label}</strong> <span style="color:var(--text-muted);font-size:11px;">(${key === 'harbor' ? registryType : key})</span></td>
                <td><code style="font-size:12px;color:var(--text-weak);">${esc(defVer)}</code></td>
                <td>${srcBadge}</td>
                <td><input data-platform="${key}" value="${esc(displayVal)}" data-initial="${esc(displayVal)}" placeholder="${esc(ph)}"
                      style="${inputStyle}" ${readonly ? 'readonly title="' + esc(__.t('js.version_config_readonly_title')) + '"' : ''}></td>
                <td style="font-size:12px;color:var(--text-weak);">${desc}</td>
            </tr>`;
        }).join('');
    } catch(e) {
        document.getElementById('ver-loading').innerHTML = '<p style="color:#dc2626;">' + __.t('js.load_failed') + ': ' + esc(e.message) + '</p>';
    }

    try {
        const res = await probeReq;
        if (handle401(res)) return;
        const data = await res.json();
        if (data && data.harbor) {
            const h = currentVersions.harbor || (currentVersions.harbor = {});
            if (data.harbor.detected_version != null) h.detected_version = data.harbor.detected_version;
            if (data.harbor.robot_support) h.robot_support = data.harbor.robot_support;
        }
        if (data && data.jenkins) {
            const j = currentVersions.jenkins || (currentVersions.jenkins = {});
            if (data.jenkins.detected_version != null) j.detected_version = data.jenkins.detected_version;
            j.credential_unavailable = !!data.jenkins.credential_unavailable;
        }
        renderHarborCompat();
        renderJenkinsCompat();
    } catch(e) {
        renderHarborCompat();
        renderJenkinsCompat();
    }
}

function renderHarborCompat() {
    const el = document.getElementById('harbor-compat');
    if (!el) return;
    const h = currentVersions.harbor || {};
    if (getRegistryType() === 'registry') {
        const ver = h.detected_version || null;
        const verText = ver ? ver : __.t('js.harbor_version_unknown');
        el.style.display = 'block';
        el.innerHTML = '<strong>📦 Container Registry</strong> · ' + __.t('js.harbor_detected_version')
            + ': <code>' + esc(verText) + '</code>';
        return;
    }
    const ver = h.detected_version || null;
    const support = h.robot_support || 'unknown';
    const isRobot = !!h.robot_account;
    // unsupported 不展示机器人账户提示；仅当确实配置了机器人账户时追加处置建议
    let badge = '', text = '';
    if (support === 'supported') { badge = '✅'; text = __.t('js.harbor_robot_supported'); }
    else if (support === 'unknown') { badge = '❓'; text = __.t('js.harbor_robot_unknown'); }
    const verText = ver ? ver : __.t('js.harbor_version_unknown');
    let extra = '';
    if (isRobot && support === 'unsupported') extra = '<strong style="color:#c81e1e;">' + __.t('js.harbor_robot_warning') + '</strong>';
    el.style.display = 'block';
    el.innerHTML = '<strong>🐳 Harbor</strong> · ' + __.t('js.harbor_detected_version')
        + ': <code>' + esc(verText) + '</code>'
        + (text !== '' ? ' · ' + badge + ' ' + text : '')
        + (extra !== '' ? ' · ' + extra : '');
}

function renderJenkinsCompat() {
    const el = document.getElementById('jenkins-compat');
    if (!el) return;
    const j = currentVersions.jenkins || {};
    if (!j.configured) { el.style.display = 'none'; return; }
    const ver = j.detected_version || null;
    // 凭据解不开时版本探测已被跳过：显示原因，而不是笼统的「未知」。
    const verText = j.credential_unavailable
        ? __.t('common.credential_unavailable')
        : (ver ? ver : __.t('js.jenkins_version_unknown'));
    el.style.display = 'block';
    el.innerHTML = '<strong>⚡ Jenkins</strong> · ' + __.t('js.jenkins_detected_version')
        + ': <code>' + esc(verText) + '</code>';
}

function getRegistryType() {
    return (currentVersions.harbor && currentVersions.harbor.registry_type) || 'harbor';
}

function getDefaultVer(key) {
    const defaults = { gitlab:'v4', gitee:'v5', github:'v3', gitea:'v1', harbor:'v2.0' };
    return defaults[key] || '';
}

export async function saveVersions() {
    // 后端 saveAll 语义：先清空覆盖表，空串或等于默认值的不落库，提交空串即清空并恢复默认。
    // 因此必须收集所有输入框的值（含空串）；仅当本次没有任何改动时才跳过提交。
    const versions = {};
    let changed = false;
    document.querySelectorAll('#ver-tbody input').forEach(inp => {
        const val = inp.value.trim();
        versions[inp.dataset.platform] = val;
        if (val !== (inp.dataset.initial || '').trim()) changed = true;
    });
    if (!changed) { toast(__.t('js.no_version_changes'), true); return; }
    try {
        const res = await fetch(VERSIONS_API, {
            method: 'PUT',
            headers: Object.assign({'Content-Type':'application/json'}, authHeaders()),
            body: JSON.stringify({versions})
        });
        if (handle401(res)) return;
        const data = await res.json();
        if (res.ok) {
            const st = document.getElementById('ver-status');
            st.style.display = 'inline';
            setTimeout(() => st.style.display = 'none', 2000);
            currentVersions = data.versions || {};
            loadVersions();
        } else {
            toast(__.apiError(data) || __.t('js.save_failed'), false);
        }
    } catch(e) { toast(__.t('js.network_error') + ': ' + e.message, false); }
}