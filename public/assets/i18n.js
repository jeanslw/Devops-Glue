/* eslint-disable curly, prefer-arrow-callback, prefer-template, camelcase, no-extra-semi, comma-dangle, keyword-spacing, no-useless-concat */
/**
 * Devops-Glue 前端国际化 (lightweight)
 *
 * 用法:
 *   __.init('zh-CN');          // 初始化（从 localStorage 恢复）
 *   __.t('map.new');           // 翻译
 *   __.lang                    // 当前语言: 'zh-CN' | 'en'
 *   __.switchTo('en');          // 切换语言（会重新渲染）
 *
 * HTML 属性:
 *   <span data-i18n="admin.home">首页</span>
 *   <input data-i18n-placeholder="admin.account_placeholder">
 *
 * 切换语言时会自动更新所有 data-i18n / data-i18n-placeholder 元素。
 * 页面会触发 'i18n-changed' 自定义事件，JS 代码可监听此事件来手动刷新动态内容。
 */
(function () {
    'use strict';

    const STORAGE_KEY = 'dg_lang';
    const LANGS = { 'zh-CN': 'zh_CN', 'en': 'en' };

    function queryLang() {
        var lang = new URLSearchParams(location.search).get('lang');
        if (lang === 'zh-CN' || lang === 'zh_CN' || lang === 'zh') return 'zh-CN';
        if (lang === 'en') return 'en';
        return '';
    }

    function detectLang() {
        var browser = (navigator.language || '').toLowerCase();
        if (browser.indexOf('zh') === 0) return 'zh-CN';
        if (browser.indexOf('en') === 0) return 'en';
        return 'en';
    }

    let currentLang = queryLang() || detectLang();
    let messages = {};
    // 语言包就绪 Promise：_load 的 XHR 完成（成功或失败）后 resolve，
    // 供依赖 __.t() 的动态渲染（如监测页静态卡片）先 await，避免首次加载时显示翻译 key。
    let resolveReady;
    const readyPromise = new Promise(function (resolve) { resolveReady = resolve; });

    window.__ = {
        get lang() { return currentLang; },

        t: function (key, params) {
            var msg = messages[key];
            if (msg === undefined || msg === null) return '';
            if (params) {
                Object.keys(params).forEach(function (k) {
                    // 用 split/join 全量替换：同一占位符可能在句中多次出现（如
                    // js.cannot_activate_mode 的 {item} 出现两次），String.replace(字符串)
                    // 只替换首个，会残留字面量 {item}。
                    msg = msg.split('{' + k + '}').join(params[k]);
                });
            }
            return msg;
        },

        // 返回一个 Promise，语言包加载完成（成功或失败）后 resolve。
        // 需在获取翻译结果前 await 它，避免首帧渲染读到 key。
        ready: function () {
            return readyPromise;
        },

        // 从结构化错误响应渲染文案：有 i18n_key 时按界面语言翻译，否则回退 message。
        apiError: function (data) {
            if (!data || typeof data !== 'object') return '';
            if (data.i18n_key) {
                var translated = window.__.t(data.i18n_key, data.params || {});
                if (translated) return translated;
            }
            return data.message || '';
        },

        init: function (lang) {
            lang = lang || queryLang() || localStorage.getItem(STORAGE_KEY) || detectLang();
            if (!LANGS[lang]) lang = 'zh-CN';
            currentLang = lang;
            localStorage.setItem(STORAGE_KEY, lang);
            this._load(currentLang);
        },

        switchTo: function (lang) {
            if (!LANGS[lang]) lang = 'zh-CN';
            currentLang = lang;
            localStorage.setItem(STORAGE_KEY, lang);
            this._load(currentLang);
        },

        _load: function (lang) {
            var self = this;
            var xhr = new XMLHttpRequest();
            xhr.open('GET', '/api/i18n/' + LANGS[lang], true);
            xhr.onload = function () {
                if (xhr.status === 200) {
                    try { messages = JSON.parse(xhr.responseText); } catch (e) {}
                }
                self._applyToDOM();
                document.dispatchEvent(new CustomEvent('i18n-changed', { detail: { lang: currentLang } }));
                resolveReady();
            };
            xhr.onerror = function () {
                self._applyToDOM();
                document.dispatchEvent(new CustomEvent('i18n-changed', { detail: { lang: currentLang } }));
                resolveReady();
            };
            xhr.send();
        },

        _applyToDOM: function () {
            var self = this;
            // data-i18n: 设置 textContent（只对纯文本元素，有子元素的跳过避免破坏 DOM 结构）
            document.querySelectorAll('[data-i18n]').forEach(function (el) {
                var key = el.getAttribute('data-i18n');
                var translated = self.t(key);
                if (!translated) return;
                // 如果元素有子元素节点（如按钮内的 <span>），只替换第一个文本节点，不破坏结构
                if (el.children.length > 0) {
                    for (var i = 0; i < el.childNodes.length; i++) {
                        if (el.childNodes[i].nodeType === 3) { // Text node
                            el.childNodes[i].nodeValue = translated;
                            return;
                        }
                    }
                    // 没有文本节点则在最前面插入
                    el.insertBefore(document.createTextNode(translated), el.firstChild);
                    return;
                }
                el.textContent = translated;
            });
            // data-i18n-placeholder: 设置 placeholder
            document.querySelectorAll('[data-i18n-placeholder]').forEach(function (el) {
                var key = el.getAttribute('data-i18n-placeholder');
                var translated = self.t(key);
                if (translated) el.setAttribute('placeholder', translated);
            });
            // data-i18n-title: 设置 title
            document.querySelectorAll('[data-i18n-title]').forEach(function (el) {
                var key = el.getAttribute('data-i18n-title');
                var translated = self.t(key);
                if (translated) el.setAttribute('title', translated);
            });
            // data-i18n-content: 设置 meta content
            document.querySelectorAll('[data-i18n-content]').forEach(function (el) {
                var key = el.getAttribute('data-i18n-content');
                var translated = self.t(key);
                if (translated) el.setAttribute('content', translated);
            });
            // 更新 <html lang>
            document.documentElement.lang = currentLang;
            // 标记 i18n 就绪，供页面淡入（配合 index.html 的 body:not(.i18n-ready) 防闪烁）
            document.body.classList.add('i18n-ready');
            // 更新页面 title
            var titleEl = document.querySelector('title[data-i18n]');
            if (titleEl) {
                var titleKey = titleEl.getAttribute('data-i18n');
                var titleText = self.t(titleKey);
                if (titleText) titleEl.textContent = titleText;
            }
            // 手动更新语言选择器的 option 文本（浏览器对 <option> 的 textContent 不敏感）
            var labels = { 'zh-CN': { zh: '中文', en: 'English' }, 'en': { zh: 'Chinese', en: 'English' } };
            var l = labels[currentLang] || labels['zh-CN'];
            ['lang-select', 'lang-select-login'].forEach(function (id) {
                var sel = document.getElementById(id);
                if (!sel) return;
                sel.querySelectorAll('option').forEach(function (opt) {
                    if (opt.value === 'zh-CN') opt.text = l.zh;
                    if (opt.value === 'en') opt.text = l.en;
                });
            });
        }
    };
})();
