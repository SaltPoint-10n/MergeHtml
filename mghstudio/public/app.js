(() => {
  'use strict';

  const TOKEN = document.querySelector('meta[name="mghstudio-token"]')?.getAttribute('content') || '';
  const PREVIEW_ORIGIN = (() => {
    const raw = document.querySelector('meta[name="mghstudio-preview-origin"]')?.getAttribute('content') || '';
    if (/^http:\/\/(?:127\.0\.0\.1|localhost):\d+$/i.test(raw)) {
      return raw;
    }
    return window.location.origin;
  })();
  let lastAssetContentWidth = 0;
  const i18n = window.MghI18n;
  const t = (key, params = null) => (i18n ? i18n.t(key, params) : key);

  const state = {
    site: null,
    sites: [],
    currentSitePath: '',
    newSiteParentLabel: 'sites',
    deleteTargetSite: null,
    configData: null,
    assetsList: { template: [], contents: [] },
    selected: null, // { type: 'group'|'content', index: number, id: string }
    leftTab: 'pages', // 'pages' | 'files'
    siteFiles: null,
    siteFilesLoading: false,
    fileNodesByPath: new Map(),
    selectedFilePath: null,
    selectedDirPath: null,
    checkedFilePaths: new Set(),
    lastCheckedFilePath: null,
    collapsedDirs: new Set(),
    fileTreeQuery: '',
    fileTreeUnreferencedOnly: false,
    viewingFile: null,
    activePreviewContentId: null,
    rightView: 'page', // 'page' | 'asset' | 'file' | 'config' | 'release'
    treeGroupsOnly: false,
    treeQuery: '',
    collapsedGroups: new Set(),
    detailEditMode: false,
    detailDirty: false,
    showMergedSource: false,
    asset: null, // { path, exists, kind, content, docTypeWarning }
    assetMode: 'preview', // 'preview' | 'source' | 'split'
    assetSplitDir: 'horizontal', // 'horizontal' (左右) | 'vertical' (上下)
    invEol: true,
    invSpace: true,
    invTab: true,
    assetDirty: false,
    assetSyntaxErrors: [],
    assetSyntaxWarnings: [],
    assetSplitTimer: null,
    configScope: 'site',
    configDirty: false,
    releaseList: [],
    releaseAvailableSites: [],
    releaseSelectedName: null,
    releaseIsNew: false,
    releaseDirty: false,
    pendingExternalReload: null,
    previewStamp: Date.now(),
  };

  const el = {
    siteSelect: document.getElementById('site-select'),
    btnNewSite: document.getElementById('btn-new-site'),
    btnDeleteSite: document.getElementById('btn-delete-site'),
    modalNewSite: document.getElementById('modal-new-site'),
    formNewSite: document.getElementById('form-new-site'),
    inputNewSiteName: document.getElementById('input-new-site-name'),
    inputNewSiteTitle: document.getElementById('input-new-site-title'),
    newSitePathPreview: document.getElementById('new-site-path-preview'),
    newSiteError: document.getElementById('new-site-error'),
    btnCloseNewSite: document.getElementById('btn-close-new-site'),
    btnCancelNewSite: document.getElementById('btn-cancel-new-site'),
    btnSubmitNewSite: document.getElementById('btn-submit-new-site'),
    modalDeleteSite: document.getElementById('modal-delete-site'),
    deleteSiteMessage: document.getElementById('delete-site-message'),
    deleteSiteName: document.getElementById('delete-site-name'),
    deleteSiteTitle: document.getElementById('delete-site-title'),
    deleteSitePath: document.getElementById('delete-site-path'),
    deleteSiteNextInfo: document.getElementById('delete-site-next-info'),
    deleteSiteError: document.getElementById('delete-site-error'),
    btnCloseDeleteSite: document.getElementById('btn-close-delete-site'),
    btnCancelDeleteSite: document.getElementById('btn-cancel-delete-site'),
    btnConfirmDeleteSite: document.getElementById('btn-confirm-delete-site'),
    navMain: document.getElementById('nav-main'),
    navConfig: document.getElementById('nav-config'),
    navRelease: document.getElementById('nav-release'),
    navDiag: document.getElementById('nav-diag'),
    diagBadge: document.getElementById('diag-badge'),
    sseStatus: document.getElementById('sse-status'),
    sseStatusText: document.getElementById('sse-status-text'),
    langSwitcher: document.getElementById('lang-switcher'),
    btnLangToggle: document.getElementById('btn-lang-toggle'),
    langBtnLabel: document.getElementById('lang-btn-label'),
    langMenu: document.getElementById('lang-menu'),
    lastUpdated: document.getElementById('last-updated'),
    btnReload: document.getElementById('btn-reload'),
    conflictBanner: document.getElementById('conflict-banner'),
    conflictText: document.getElementById('conflict-text'),
    btnConflictReload: document.getElementById('btn-conflict-reload'),
    btnConflictKeep: document.getElementById('btn-conflict-keep'),
    legacyConfigBanner: document.getElementById('legacy-config-banner'),
    legacyConfigText: document.getElementById('legacy-config-text'),
    btnLegacyUpgrade: document.getElementById('btn-legacy-upgrade'),
    btnLegacyDismiss: document.getElementById('btn-legacy-dismiss'),
    modalConfigUpgrade: document.getElementById('modal-config-upgrade'),
    btnCloseConfigUpgrade: document.getElementById('btn-close-config-upgrade'),
    configUpgradeMessage: document.getElementById('config-upgrade-message'),
    configUpgradeList: document.getElementById('config-upgrade-list'),
    configUpgradeError: document.getElementById('config-upgrade-error'),
    btnCancelConfigUpgrade: document.getElementById('btn-cancel-config-upgrade'),
    btnConfirmConfigUpgrade: document.getElementById('btn-confirm-config-upgrade'),
    toast: document.getElementById('toast'),
    workspace: document.getElementById('workspace'),
    leftCol: document.getElementById('left-col'),
    leftTabPages: document.getElementById('left-tab-pages'),
    leftTabFiles: document.getElementById('left-tab-files'),
    leftPagesTop: document.getElementById('left-pages-top'),
    leftFilesTop: document.getElementById('left-files-top'),
    leftPagesBottom: document.getElementById('left-pages-bottom'),
    leftFilesBottom: document.getElementById('left-files-bottom'),
    treePane: document.getElementById('tree-pane'),
    resizerV: document.getElementById('resizer-v'),
    resizerH: document.getElementById('resizer-h'),
    btnToggleMode: document.getElementById('btn-toggle-mode'),
    btnAddGroup: document.getElementById('btn-add-group'),
    btnAddContent: document.getElementById('btn-add-content'),
    treeSearch: document.getElementById('tree-search'),
    btnTreeExpandToggle: document.getElementById('btn-tree-expand-toggle'),
    treeContainer: document.getElementById('tree-container'),
    fileSummaryLabel: document.getElementById('file-summary-label'),
    btnNewFile: document.getElementById('btn-new-file'),
    btnDeleteFiles: document.getElementById('btn-delete-files'),
    fileTreeSearch: document.getElementById('file-tree-search'),
    btnFileTreeExpandToggle: document.getElementById('btn-file-tree-expand-toggle'),
    btnFilterUnreferenced: document.getElementById('btn-filter-unreferenced'),
    fileUnrefCount: document.getElementById('file-unref-count'),
    btnSelectUnreferenced: document.getElementById('btn-select-unreferenced'),
    btnClearFileSelection: document.getElementById('btn-clear-file-selection'),
    fileTreeContainer: document.getElementById('file-tree-container'),
    fileRefsTitle: document.getElementById('file-refs-title'),
    fileRefsCount: document.getElementById('file-refs-count'),
    fileRefsActions: document.getElementById('file-refs-actions'),
    fileRefsContainer: document.getElementById('file-refs-container'),
    detailTitle: document.getElementById('detail-title'),
    detailActions: document.getElementById('detail-actions'),
    detailContainer: document.getElementById('detail-container'),
    viewPage: document.getElementById('view-page'),
    viewAsset: document.getElementById('view-asset'),
    viewFile: document.getElementById('view-file'),
    viewConfig: document.getElementById('view-config'),
    viewRelease: document.getElementById('view-release'),
    btnFileBackPage: document.getElementById('btn-file-back-page'),
    fileViewBadge: document.getElementById('file-view-badge'),
    fileViewTitle: document.getElementById('file-view-title'),
    fileViewMeta: document.getElementById('file-view-meta'),
    fileViewRelPath: document.getElementById('file-view-rel-path'),
    btnCopyFilePath: document.getElementById('btn-copy-file-path'),
    btnFileOpenConfig: document.getElementById('btn-file-open-config'),
    fileViewWarn: document.getElementById('file-view-warn'),
    fileViewImageWrap: document.getElementById('file-view-image-wrap'),
    fileViewImg: document.getElementById('file-view-img'),
    fileViewImageMeta: document.getElementById('file-view-image-meta'),
    fileViewAce: document.getElementById('file-view-ace'),
    fileViewText: document.getElementById('file-view-text'),
    fileViewBinary: document.getElementById('file-view-binary'),
    modalSyntaxWarn: document.getElementById('modal-syntax-warn'),
    syntaxWarnMessage: document.getElementById('syntax-warn-message'),
    syntaxWarnList: document.getElementById('syntax-warn-list'),
    btnCloseSyntaxWarn: document.getElementById('btn-close-syntax-warn'),
    btnCancelSyntaxWarn: document.getElementById('btn-cancel-syntax-warn'),
    btnConfirmForceSave: document.getElementById('btn-confirm-force-save'),
    modalConfirm: document.getElementById('modal-confirm'),
    modalConfirmHeader: document.getElementById('modal-confirm-header'),
    modalConfirmTitle: document.getElementById('modal-confirm-title'),
    modalConfirmMessage: document.getElementById('modal-confirm-message'),
    btnCloseConfirm: document.getElementById('btn-close-confirm'),
    btnCancelConfirm: document.getElementById('btn-cancel-confirm'),
    btnOkConfirm: document.getElementById('btn-ok-confirm'),
    modalNewFile: document.getElementById('modal-new-file'),
    formNewFile: document.getElementById('form-new-file'),
    newFileError: document.getElementById('new-file-error'),
    selectNewFileTemplate: document.getElementById('select-new-file-template'),
    inputNewFileDir: document.getElementById('input-new-file-dir'),
    inputNewFileName: document.getElementById('input-new-file-name'),
    inputNewFileTitle: document.getElementById('input-new-file-title'),
    newFilePathPreview: document.getElementById('new-file-path-preview'),
    btnCloseNewFile: document.getElementById('btn-close-new-file'),
    btnCancelNewFile: document.getElementById('btn-cancel-new-file'),
    btnSubmitNewFile: document.getElementById('btn-submit-new-file'),
    modalDeleteFiles: document.getElementById('modal-delete-files'),
    deleteFilesMessage: document.getElementById('delete-files-message'),
    deleteFilesRefWarn: document.getElementById('delete-files-ref-warn'),
    deleteFilesList: document.getElementById('delete-files-list'),
    deleteFilesError: document.getElementById('delete-files-error'),
    btnCloseDeleteFiles: document.getElementById('btn-close-delete-files'),
    btnCancelDeleteFiles: document.getElementById('btn-cancel-delete-files'),
    btnConfirmDeleteFiles: document.getElementById('btn-confirm-delete-files'),
    datalistSiteDirs: document.getElementById('datalist-site-dirs'),
    releasePathLabel: document.getElementById('release-path-label'),
    releaseDirty: document.getElementById('release-dirty'),
    releaseErrors: document.getElementById('release-errors'),
    releaseList: document.getElementById('release-list'),
    releaseFormContainer: document.getElementById('release-form-container'),
    releaseBuildResult: document.getElementById('release-build-result'),
    releaseBuildBody: document.getElementById('release-build-body'),
    btnReleaseNew: document.getElementById('btn-release-new'),
    btnReleaseDup: document.getElementById('btn-release-dup'),
    btnReleaseDelete: document.getElementById('btn-release-delete'),
    btnReleaseSave: document.getElementById('btn-release-save'),
    btnReleaseBuild: document.getElementById('btn-release-build'),
    pagePreviewTitle: document.getElementById('page-preview-title'),
    pagePreviewSub: document.getElementById('page-preview-sub'),
    pageRefBar: document.getElementById('page-ref-bar'),
    pageRefValue: document.getElementById('page-ref-value'),
    btnCopyPageRef: document.getElementById('btn-copy-page-ref'),
    viewportSwitcher: document.getElementById('viewport-switcher'),
    btnToggleMergedSource: document.getElementById('btn-toggle-merged-source'),
    linkOpenPreview: document.getElementById('link-open-preview'),
    pageIframe: document.getElementById('page-iframe'),
    pageDocTitleBar: document.getElementById('page-doc-title-bar'),
    pageDocFavicon: document.getElementById('page-doc-favicon'),
    pageDocTitle: document.getElementById('page-doc-title'),
    mergedSource: document.getElementById('merged-source'),
    pageEmpty: document.getElementById('page-empty'),
    btnBackPage: document.getElementById('btn-back-page'),
    assetKindBadge: document.getElementById('asset-kind-badge'),
    assetPathTitle: document.getElementById('asset-path-title'),
    assetDirty: document.getElementById('asset-dirty'),
    assetSyntaxStatus: document.getElementById('asset-syntax-status'),
    assetModeTabs: document.getElementById('asset-mode-tabs'),
    btnAssetSplitDir: document.getElementById('btn-asset-split-dir'),
    assetFitToggleWrap: document.getElementById('asset-fit-toggle-wrap'),
    chkAssetFit: document.getElementById('chk-asset-fit'),
    scrollSyncToggleWrap: document.getElementById('scroll-sync-toggle-wrap'),
    chkScrollSync: document.getElementById('chk-scroll-sync'),
    invisiblesToggleWrap: document.getElementById('invisibles-toggle-wrap'),
    chkInvEol: document.getElementById('chk-inv-eol'),
    chkInvSpace: document.getElementById('chk-inv-space'),
    chkInvTab: document.getElementById('chk-inv-tab'),
    markerToggleWrap: document.getElementById('marker-toggle-wrap'),
    chkMghMarkers: document.getElementById('chk-mgh-markers'),
    btnSaveAsset: document.getElementById('btn-save-asset'),
    assetRelPath: document.getElementById('asset-rel-path'),
    btnCopyAssetPath: document.getElementById('btn-copy-asset-path'),
    assetDoctypeWarn: document.getElementById('asset-doctype-warn'),
    assetStage: document.getElementById('asset-stage'),
    assetPreviewWrap: document.getElementById('asset-preview-wrap'),
    assetIframeViewport: document.getElementById('asset-iframe-viewport'),
    assetZoomBadge: document.getElementById('asset-zoom-badge'),
    resizerAssetSplit: document.getElementById('resizer-asset-split'),
    assetIframe: document.getElementById('asset-iframe'),
    assetDocTitleBar: document.getElementById('asset-doc-title-bar'),
    assetDocTitle: document.getElementById('asset-doc-title'),
    assetAceEditor: document.getElementById('asset-ace-editor'),
    assetEditor: document.getElementById('asset-editor'),
    configTitle: document.getElementById('config-title'),
    configPathLabel: document.getElementById('config-path-label'),
    configScopeTabs: document.getElementById('config-scope-tabs'),
    configScopeDesc: document.getElementById('config-scope-desc'),
    configDirty: document.getElementById('config-dirty'),
    btnConfigReset: document.getElementById('btn-config-reset'),
    btnConfigSave: document.getElementById('btn-config-save'),
    configErrors: document.getElementById('config-errors'),
    configContainer: document.getElementById('config-container'),
    diagDrawer: document.getElementById('diag-drawer'),
    btnRunCheck: document.getElementById('btn-run-check'),
    btnCloseDiag: document.getElementById('btn-close-diag'),
    diagSummary: document.getElementById('diag-summary'),
    diagList: document.getElementById('diag-list'),
    datalistTemplates: document.getElementById('datalist-templates'),
    datalistContents: document.getElementById('datalist-contents'),
  };

  function esc(str) {
    return String(str ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  let toastTimer = null;
  function showToast(msg, isError = false) {
    el.toast.textContent = msg;
    el.toast.className = 'toast' + (isError ? ' toast-error' : '');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => el.toast.classList.add('hidden'), isError ? 4500 : 2500);
  }

  function markUpdated() {
    const now = new Date();
    const locale = i18n?.getLangMeta()?.locale || 'ja-JP';
    el.lastUpdated.textContent = t('topbar.updated', { time: now.toLocaleTimeString(locale) });
  }

  async function api(path, options = {}) {
    const headers = Object.assign({}, options.headers || {});
    const method = (options.method || 'GET').toUpperCase();
    if (method !== 'GET' && method !== 'HEAD') {
      headers['X-MghStudio-Token'] = TOKEN;
      if (options.body !== undefined && !headers['Content-Type']) {
        headers['Content-Type'] = 'application/json; charset=utf-8';
      }
    }
    const res = await fetch(path, { ...options, headers });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
      throw new Error(data.error || `HTTP ${res.status}`);
    }
    return data;
  }

  function isAnyDirty() {
    return state.detailDirty || state.assetDirty || state.configDirty || state.releaseDirty;
  }

  function setRightView(view) {
    state.rightView = view;
    el.viewPage.classList.toggle('hidden', view !== 'page');
    el.viewAsset.classList.toggle('hidden', view !== 'asset');
    el.viewFile?.classList.toggle('hidden', view !== 'file');
    el.viewConfig.classList.toggle('hidden', view !== 'config');
    el.viewRelease.classList.toggle('hidden', view !== 'release');
    el.navMain.classList.toggle('active', view !== 'config' && view !== 'release');
    el.navConfig.classList.toggle('active', view === 'config');
    el.navRelease.classList.toggle('active', view === 'release');
    if (view === 'asset' && assetAce) {
      requestAnimationFrame(() => assetAce.resize());
    } else if (view === 'file' && fileViewAce) {
      requestAnimationFrame(() => fileViewAce.resize());
    }
  }

  // ---- Ace Editor Integration ----
  let assetAce = null;
  let fileViewAce = null;
  let aceSilentChange = false;
  let onAceEditorScroll = null;

  function getAceModeForPath(relPath) {
    const ext = String(relPath || '').split('.').pop()?.toLowerCase() || '';
    switch (ext) {
      case 'html':
      case 'htm':
        return 'ace/mode/html';
      case 'css':
        return 'ace/mode/css';
      case 'js':
      case 'mjs':
        return 'ace/mode/javascript';
      case 'json':
        return 'ace/mode/json';
      case 'xml':
      case 'svg':
        return 'ace/mode/xml';
      case 'md':
        return 'ace/mode/markdown';
      default:
        return 'ace/mode/text';
    }
  }

  function supportsSyntaxWorker(mode) {
    return mode === 'ace/mode/html'
      || mode === 'ace/mode/css'
      || mode === 'ace/mode/javascript'
      || mode === 'ace/mode/json';
  }

  function updateAssetSyntaxStatus() {
    const btn = el.assetSyntaxStatus;
    if (!btn) return;
    if (!assetAce || !state.asset) {
      state.assetSyntaxErrors = [];
      state.assetSyntaxWarnings = [];
      btn.classList.add('hidden');
      return;
    }
    const mode = getAceModeForPath(state.asset.path);
    if (!supportsSyntaxWorker(mode)) {
      state.assetSyntaxErrors = [];
      state.assetSyntaxWarnings = [];
      btn.classList.add('hidden');
      return;
    }
    const annotations = assetAce.getSession().getAnnotations() || [];
    const errors = annotations.filter(a => a.type === 'error');
    const warnings = annotations.filter(a => a.type === 'warning');
    state.assetSyntaxErrors = errors;
    state.assetSyntaxWarnings = warnings;

    btn.classList.remove('hidden', 'status-error', 'status-warn', 'status-ok');
    if (errors.length > 0) {
      btn.classList.add('status-error');
      btn.textContent = t('syntax.errors', { count: errors.length });
      btn.title = t('syntax.jumpFirstError');
    } else if (warnings.length > 0) {
      btn.classList.add('status-warn');
      btn.textContent = t('syntax.warnings', { count: warnings.length });
      btn.title = t('syntax.jumpFirstWarn');
    } else {
      btn.classList.add('status-ok');
      btn.textContent = t('syntax.ok');
      btn.title = t('syntax.okTitle');
    }
  }

  function formatPageReference(contentId, groupId) {
    const active = state.sites.find(s => s.active || s.path === state.currentSitePath);
    const siteLabel = active?.label && active.label !== '.' ? active.label.replace(/\/+$/, '') : (state.site?.siteName || '');
    const parts = [];
    if (siteLabel) parts.push(`site=${siteLabel}`);
    if (groupId) parts.push(`group=${groupId}`);
    if (contentId) parts.push(`content=${contentId}`);
    return parts.join(' ');
  }

  function formatWorkspaceRelativePath(siteRelPath) {
    const rel = String(siteRelPath || '').replace(/^\/+/, '');
    if (!rel) return '';
    const active = state.sites.find(s => s.active || s.path === state.currentSitePath);
    const prefix = active?.label && active.label !== '.' ? active.label.replace(/\/+$/, '') : '';
    return prefix ? `${prefix}/${rel}` : rel;
  }

  async function copyTextToClipboard(text) {
    const value = String(text || '');
    if (!value) return;
    try {
      if (navigator.clipboard && navigator.clipboard.writeText) {
        await navigator.clipboard.writeText(value);
      } else {
        throw new Error('fallback');
      }
    } catch (_) {
      const ta = document.createElement('textarea');
      ta.value = value;
      ta.style.position = 'fixed';
      ta.style.opacity = '0';
      document.body.appendChild(ta);
      ta.select();
      document.execCommand('copy');
      ta.remove();
    }
    showToast(t('toast.pathCopied', { path: value }));
  }

  function applyInvisiblesSettings() {
    const any = Boolean(state.invEol || state.invSpace || state.invTab);
    if (assetAce) assetAce.setShowInvisibles(any);
    if (fileViewAce) fileViewAce.setShowInvisibles(any);
    for (const host of [el.assetAceEditor, el.fileViewAce]) {
      if (!host) continue;
      host.classList.toggle('hide-inv-eol', !state.invEol);
      host.classList.toggle('hide-inv-space', !state.invSpace);
      host.classList.toggle('hide-inv-tab', !state.invTab);
    }
  }

  function initAceEditors() {
    if (!window.ace || !el.assetAceEditor) {
      el.assetAceEditor?.classList.add('hidden');
      el.assetEditor?.classList.remove('hidden');
      return;
    }
    window.ace.config.set('basePath', '/assets/vendor/ace');
    window.ace.config.set('modePath', '/assets/vendor/ace');
    window.ace.config.set('themePath', '/assets/vendor/ace');
    window.ace.config.set('workerPath', '/assets/vendor/ace');

    assetAce = window.ace.edit(el.assetAceEditor);
    assetAce.setTheme('ace/theme/tomorrow_night');
    assetAce.setOptions({
      fontSize: '13px',
      showPrintMargin: false,
      tabSize: 2,
      useSoftTabs: true,
      wrap: false,
      useWorker: true,
    });
    assetAce.commands.addCommand({
      name: 'mghSaveAsset',
      bindKey: { win: 'Ctrl-S', mac: 'Command-S' },
      exec: () => saveCurrentAsset(false),
    });
    assetAce.getSession().on('change', () => {
      if (aceSilentChange) return;
      state.assetDirty = true;
      el.assetDirty.classList.remove('hidden');
    });
    assetAce.getSession().on('changeAnnotation', () => {
      updateAssetSyntaxStatus();
    });
    assetAce.getSession().on('changeScrollTop', () => {
      if (typeof onAceEditorScroll === 'function') onAceEditorScroll();
    });

    if (el.fileViewAce) {
      fileViewAce = window.ace.edit(el.fileViewAce);
      fileViewAce.setTheme('ace/theme/tomorrow_night');
      fileViewAce.setOptions({
        readOnly: true,
        highlightActiveLine: false,
        highlightGutterLine: false,
        showPrintMargin: false,
        fontSize: '13px',
        useWorker: false,
      });
    }
    applyInvisiblesSettings();
  }

  function getAssetEditorValue() {
    if (assetAce) return assetAce.getValue();
    return el.assetEditor?.value ?? '';
  }

  function setAssetEditorValue(content, relPath) {
    const text = String(content ?? '');
    if (assetAce) {
      const session = assetAce.getSession();
      const mode = getAceModeForPath(relPath);
      session.setUseWorker(supportsSyntaxWorker(mode));
      session.setMode(mode);
      aceSilentChange = true;
      try {
        assetAce.setValue(text, -1);
        session.getUndoManager().reset();
      } finally {
        aceSilentChange = false;
      }
      state.assetSyntaxErrors = [];
      state.assetSyntaxWarnings = [];
      updateAssetSyntaxStatus();
      requestAnimationFrame(() => assetAce.resize());
    } else if (el.assetEditor) {
      el.assetEditor.value = text;
    }
  }

  let pendingConfirmResolve = null;

  function resolveConfirmModal(accepted) {
    if (el.modalConfirm) {
      el.modalConfirm.classList.add('hidden');
    }
    const resolve = pendingConfirmResolve;
    pendingConfirmResolve = null;
    if (resolve) resolve(Boolean(accepted));
  }

  function showConfirmModal(message, { danger = false, title = null, okLabel = null } = {}) {
    if (!el.modalConfirm || !el.modalConfirmMessage || !el.btnOkConfirm) {
      return Promise.resolve(false);
    }
    if (pendingConfirmResolve) {
      resolveConfirmModal(false);
    }
    el.modalConfirmHeader?.classList.toggle('modal-header-danger', Boolean(danger));
    if (el.modalConfirmTitle) {
      el.modalConfirmTitle.textContent = title || (danger ? t('detail.delete') : 'OK');
    }
    el.modalConfirmMessage.textContent = message;
    el.btnOkConfirm.textContent = okLabel || (danger ? t('modal.executeDelete') : 'OK');
    el.btnOkConfirm.classList.toggle('btn-danger', Boolean(danger));
    el.btnOkConfirm.classList.toggle('btn-primary', !danger);
    el.modalConfirm.classList.remove('hidden');
    setTimeout(() => (danger ? el.btnCancelConfirm : el.btnOkConfirm)?.focus(), 0);
    return new Promise((resolve) => {
      pendingConfirmResolve = resolve;
    });
  }

  function openSyntaxWarnModal(errors) {
    if (!el.modalSyntaxWarn) return;
    el.syntaxWarnMessage.textContent = t('modal.syntaxWarnLeadCount', { count: errors.length });
    el.syntaxWarnList.innerHTML = errors.slice(0, 30).map(err => {
      const lineNo = Number.isFinite(err.row) ? (err.row + 1) : 1;
      return `<li><span class="syntax-warn-line">L${lineNo}</span><span>${esc(err.text || '')}</span></li>`;
    }).join('');
    el.modalSyntaxWarn.classList.remove('hidden');
    setTimeout(() => el.btnCancelSyntaxWarn?.focus(), 0);
  }

  function closeSyntaxWarnModal(focusFirstError = false) {
    el.modalSyntaxWarn?.classList.add('hidden');
    if (focusFirstError && assetAce && state.assetSyntaxErrors.length > 0) {
      const first = state.assetSyntaxErrors[0];
      const row = Number.isFinite(first.row) ? first.row + 1 : 1;
      const col = Number.isFinite(first.column) ? first.column : 0;
      assetAce.focus();
      assetAce.gotoLine(row, col, true);
    }
  }

  function getActiveRightFilePath() {
    if (state.rightView === 'asset' && state.asset?.path) {
      return state.asset.path;
    }
    if (state.rightView === 'file' && state.viewingFile?.path) {
      return state.viewingFile.path;
    }
    return null;
  }

  function syncFileTreeSelectionToRightView() {
    const activePath = getActiveRightFilePath();
    if (!activePath || !state.fileNodesByPath.has(activePath)) return false;
    const node = state.fileNodesByPath.get(activePath);
    if (!node || node.type !== 'file') return false;
    state.selectedFilePath = activePath;
    const slashIdx = activePath.lastIndexOf('/');
    state.selectedDirPath = slashIdx >= 0 ? activePath.slice(0, slashIdx) : '';
    if (slashIdx >= 0) {
      const parts = activePath.slice(0, slashIdx).split('/');
      let cur = '';
      for (const p of parts) {
        cur = cur ? `${cur}/${p}` : p;
        state.collapsedDirs.delete(cur);
      }
    }
    renderFileTree();
    renderFileReferences();
    requestAnimationFrame(() => {
      const selectedEl = el.fileTreeContainer?.querySelector('.tree-node.selected');
      selectedEl?.scrollIntoView({ block: 'nearest' });
    });
    return true;
  }

  function setLeftTab(tab) {
    const nextTab = tab === 'files' ? 'files' : 'pages';
    state.leftTab = nextTab;
    const isFiles = nextTab === 'files';
    el.leftTabPages?.classList.toggle('active', !isFiles);
    el.leftTabPages?.setAttribute('aria-selected', isFiles ? 'false' : 'true');
    el.leftTabFiles?.classList.toggle('active', isFiles);
    el.leftTabFiles?.setAttribute('aria-selected', isFiles ? 'true' : 'false');
    el.leftPagesTop?.classList.toggle('hidden', isFiles);
    el.leftPagesBottom?.classList.toggle('hidden', isFiles);
    el.leftFilesTop?.classList.toggle('hidden', !isFiles);
    el.leftFilesBottom?.classList.toggle('hidden', !isFiles);
    if (isFiles) {
      if (!state.siteFiles) {
        loadSiteFiles(true).then(() => {
          if (state.leftTab === 'files') {
            syncFileTreeSelectionToRightView();
          }
        });
      } else {
        if (!syncFileTreeSelectionToRightView()) {
          renderFileTree();
          renderFileReferences();
        }
      }
    }
  }

  // ---- Site Switcher / Create / Delete ----
  async function loadSites() {
    const data = await api('/api/sites');
    applySitesPayload(data);
  }

  function applySitesPayload(data) {
    state.sites = Array.isArray(data?.sites) ? data.sites : [];
    state.currentSitePath = data?.currentPath || state.site?.siteDir || '';
    state.newSiteParentLabel = data?.newSiteParentLabel || 'sites';
    renderSiteSwitcher();
  }

  function renderSiteSwitcher() {
    if (!el.siteSelect) return;
    if (!state.sites.length) {
      el.siteSelect.innerHTML = '<option value="">サイトなし</option>';
      el.btnDeleteSite.disabled = true;
      return;
    }
    el.siteSelect.innerHTML = state.sites.map(item => {
      const titleSuffix = item.title ? ` — ${item.title}` : '';
      const label = `${item.label}${titleSuffix}`;
      const selected = item.active || item.path === state.currentSitePath ? ' selected' : '';
      return `<option value="${esc(item.path)}"${selected}>${esc(label)}</option>`;
    }).join('');

    const active = state.sites.find(s => s.active || s.path === state.currentSitePath) || state.sites[0];
    if (active) {
      el.siteSelect.value = active.path;
      el.siteSelect.title = `現在のサイト: ${active.path}`;
      el.btnDeleteSite.disabled = !active.deletable;
      el.btnDeleteSite.title = active.deletable
        ? `サイト「${active.label}」を削除`
        : '最後の 1 サイトは削除できません';
    }
  }

  async function applySwitchedSiteState(siteData, sitesPayload, assetsData, toastMsg = '') {
    state.site = siteData;
    state.selected = null;
    state.siteFiles = null;
    state.fileNodesByPath = new Map();
    state.selectedFilePath = null;
    state.selectedDirPath = null;
    state.checkedFilePaths = new Set();
    state.lastCheckedFilePath = null;
    state.collapsedDirs = new Set();
    state.viewingFile = null;
    state.activePreviewContentId = null;
    state.collapsedGroups = new Set();
    state.detailEditMode = false;
    state.detailDirty = false;
    state.asset = null;
    state.assetDirty = false;
    state.configData = null;
    state.configDirty = false;
    state.pendingExternalReload = null;
    state.previewStamp = Date.now();
    el.conflictBanner.classList.add('hidden');
    el.assetDirty.classList.add('hidden');
    el.configDirty.classList.add('hidden');

    if (sitesPayload) {
      applySitesPayload(sitesPayload);
    } else {
      await loadSites();
    }
    if (assetsData) {
      state.assetsList = assetsData;
      el.datalistTemplates.innerHTML = (assetsData.template || []).map(p => `<option value="${esc(p)}">`).join('');
      el.datalistContents.innerHTML = (assetsData.contents || []).map(p => `<option value="${esc(p)}">`).join('');
    } else {
      await loadAssetsList();
    }

    renderDiag(siteData.check);
    markUpdated();
    setRightView('page');
    if (state.leftTab === 'files') {
      loadSiteFiles(false);
    }
    if (siteData.contents && siteData.contents.length > 0) {
      const topIdx = siteData.contents.findIndex(c => getPageId(c) === 'top');
      selectContent(topIdx >= 0 ? topIdx : 0, true);
    } else if (siteData.groups && siteData.groups.length > 0) {
      selectGroup(0, true);
    } else {
      renderTree();
      renderDetail();
      refreshPagePreview();
    }
    if (toastMsg) showToast(toastMsg);
  }

  async function switchSite(targetPath) {
    if (!targetPath || targetPath === state.currentSitePath) return;
    if (isAnyDirty() && !(await showConfirmModal(t('confirm.discardSwitchSite')))) {
      renderSiteSwitcher();
      return;
    }
    try {
      const res = await api('/api/sites/switch', {
        method: 'POST',
        body: JSON.stringify({ path: targetPath }),
      });
      await applySwitchedSiteState(res.site, res.sites, res.assetsList, t('toast.siteSwitched', { name: res.site.siteName }));
    } catch (e) {
      renderSiteSwitcher();
      showToast(e.message, true);
    }
  }

  function updateNewSitePathPreview() {
    const rawName = (el.inputNewSiteName.value || '').trim();
    const base = state.newSiteParentLabel && state.newSiteParentLabel !== '.' ? `${state.newSiteParentLabel}/` : '';
    el.newSitePathPreview.textContent = `${base}${rawName || t('modal.siteNameToken')}`;
  }

  async function openNewSiteModal() {
    if (isAnyDirty() && !(await showConfirmModal(t('confirm.discardNewSite')))) {
      return;
    }
    el.inputNewSiteName.value = '';
    el.inputNewSiteTitle.value = '';
    el.newSiteError.classList.add('hidden');
    el.newSiteError.textContent = '';
    updateNewSitePathPreview();
    el.modalNewSite.classList.remove('hidden');
    setTimeout(() => el.inputNewSiteName.focus(), 0);
  }

  function closeNewSiteModal() {
    el.modalNewSite.classList.add('hidden');
  }

  async function submitNewSite(ev) {
    ev.preventDefault();
    const name = el.inputNewSiteName.value.trim();
    const title = el.inputNewSiteTitle.value.trim();
    el.newSiteError.classList.add('hidden');
    el.btnSubmitNewSite.disabled = true;
    try {
      const res = await api('/api/sites', {
        method: 'POST',
        body: JSON.stringify({ name, title }),
      });
      closeNewSiteModal();
      await applySwitchedSiteState(res.site, res.sites, res.assetsList, t('toast.siteCreated', { name: res.site.siteName }));
    } catch (e) {
      el.newSiteError.textContent = e.message;
      el.newSiteError.classList.remove('hidden');
    } finally {
      el.btnSubmitNewSite.disabled = false;
    }
  }

  function openDeleteSiteModal() {
    const active = state.sites.find(s => s.active || s.path === state.currentSitePath);
    if (!active || !active.deletable) {
      showToast(t('toast.noDeletableSite'), true);
      return;
    }
    state.deleteTargetSite = active;
    const parentOf = (p) => String(p || '').replace(/[\\/]+[^\\/]+$/, '').toLowerCase();
    const activeParent = parentOf(active.path);
    const nextSite = state.sites.find(s => s.path !== active.path && parentOf(s.path) === activeParent)
      || state.sites.find(s => s.path !== active.path);
    el.deleteSiteMessage.textContent = t('modal.deleteSiteLead', { label: active.label });
    el.deleteSiteName.textContent = active.name;
    el.deleteSiteTitle.textContent = active.title || t('detail.unset');
    el.deleteSitePath.textContent = active.path;
    el.deleteSiteNextInfo.textContent = nextSite
      ? t('modal.deleteSiteNextInfo', { label: nextSite.label })
      : '';
    el.deleteSiteError.classList.add('hidden');
    el.deleteSiteError.textContent = '';
    el.modalDeleteSite.classList.remove('hidden');
    setTimeout(() => el.btnCancelDeleteSite.focus(), 0);
  }

  function closeDeleteSiteModal() {
    state.deleteTargetSite = null;
    el.modalDeleteSite.classList.add('hidden');
  }

  async function confirmDeleteSite() {
    const target = state.deleteTargetSite;
    if (!target) return;
    el.deleteSiteError.classList.add('hidden');
    el.btnConfirmDeleteSite.disabled = true;
    try {
      const res = await api('/api/sites', {
        method: 'DELETE',
        body: JSON.stringify({ path: target.path, confirm: true }),
      });
      closeDeleteSiteModal();
      await applySwitchedSiteState(
        res.site,
        res.sites,
        res.assetsList,
        t('toast.siteDeletedAndSwitched', { deleted: target.label, next: res.site.siteName })
      );
    } catch (e) {
      el.deleteSiteError.textContent = e.message;
      el.deleteSiteError.classList.remove('hidden');
    } finally {
      el.btnConfirmDeleteSite.disabled = false;
    }
  }

  // ---- Data loading ----
  async function loadSite(preserveSelection = true) {
    const prevSel = preserveSelection ? state.selected : null;
    const prevScroll = el.treeContainer.scrollTop;
    const data = await api('/api/site');
    state.site = data;
    state.currentSitePath = data.siteDir || state.currentSitePath;
    renderSiteSwitcher();
    renderDiag(data.check);
    markUpdated();

    if (prevSel) {
      restoreSelection(prevSel);
    } else if (!state.selected) {
      pickInitialSelection();
    }

    renderTree();
    el.treeContainer.scrollTop = prevScroll;
    if (!state.detailEditMode) {
      renderDetail();
    }
    if (state.rightView === 'page') {
      refreshPagePreview();
    }
    checkLegacyConfigStatus(data);
  }

  const legacyPromptedSites = new Set();
  const legacyDismissedSites = new Set();

  function checkLegacyConfigStatus(siteData) {
    const status = siteData?.configStatus;
    const siteKey = siteData?.siteDir || siteData?.siteName || '';
    if (!status || !status.needsUpgrade || !Array.isArray(status.legacyScopes) || status.legacyScopes.length === 0) {
      el.legacyConfigBanner?.classList.add('hidden');
      el.modalConfigUpgrade?.classList.add('hidden');
      return;
    }
    const labels = status.legacyScopes.map(s => `${s.label} (${s.configVer})`).join(', ');
    if (el.legacyConfigText) {
      el.legacyConfigText.textContent = t('legacy.bannerMessage', { files: labels, latest: status.latestConfigVer || '2.1.0' });
    }
    if (!legacyDismissedSites.has(siteKey)) {
      el.legacyConfigBanner?.classList.remove('hidden');
    } else {
      el.legacyConfigBanner?.classList.add('hidden');
    }
    if (!legacyPromptedSites.has(siteKey)) {
      legacyPromptedSites.add(siteKey);
      openConfigUpgradeModal(status);
    }
  }

  function openConfigUpgradeModal(status = null) {
    const st = status || state.site?.configStatus;
    if (!st || !st.needsUpgrade || !el.modalConfigUpgrade) return;
    const latest = st.latestConfigVer || '2.1.0';
    if (el.configUpgradeMessage) {
      el.configUpgradeMessage.textContent = t('legacy.modalMessage', { latest });
    }
    if (el.configUpgradeList) {
      el.configUpgradeList.innerHTML = (st.legacyScopes || []).map(item =>
        `<li><span class="syntax-warn-line">${esc(item.configVer)} → ${esc(latest)}</span><span>${esc(item.label)} — <code>${esc(item.path)}</code></span></li>`
      ).join('');
    }
    el.configUpgradeError?.classList.add('hidden');
    el.modalConfigUpgrade.classList.remove('hidden');
  }

  function closeConfigUpgradeModal() {
    el.modalConfigUpgrade?.classList.add('hidden');
  }

  async function executeConfigUpgrade() {
    const status = state.site?.configStatus;
    const scopes = (status?.legacyScopes || []).map(s => s.scope);
    const scopeParam = scopes.includes('site') && scopes.includes('studio')
      ? 'all'
      : (scopes[0] || 'site');
    if (el.btnConfirmConfigUpgrade) el.btnConfirmConfigUpgrade.disabled = true;
    if (el.btnLegacyUpgrade) el.btnLegacyUpgrade.disabled = true;
    el.configUpgradeError?.classList.add('hidden');
    try {
      const res = await api('/api/config/upgrade', {
        method: 'POST',
        body: JSON.stringify({ scope: scopeParam }),
      });
      closeConfigUpgradeModal();
      el.legacyConfigBanner?.classList.add('hidden');
      showToast(t('legacy.upgradeSuccess', { latest: res.toVer || '2.1.0' }));
      await loadSite(true);
      if (state.rightView === 'config') {
        await openConfigView(state.configScope);
      }
    } catch (e) {
      if (el.configUpgradeError) {
        el.configUpgradeError.textContent = e.message;
        el.configUpgradeError.classList.remove('hidden');
      }
      showToast(t('legacy.upgradeFailed'), true);
    } finally {
      if (el.btnConfirmConfigUpgrade) el.btnConfirmConfigUpgrade.disabled = false;
      if (el.btnLegacyUpgrade) el.btnLegacyUpgrade.disabled = false;
    }
  }

  async function loadAssetsList() {
    try {
      const list = await api('/api/assets-list');
      state.assetsList = list;
      el.datalistTemplates.innerHTML = list.template.map(p => `<option value="${esc(p)}">`).join('');
      el.datalistContents.innerHTML = list.contents.map(p => `<option value="${esc(p)}">`).join('');
    } catch (_) {}
  }

  function getPageId(item) {
    return item?.raw?.pageid || item?.raw?.contentid || '';
  }

  function getPageCaption(item, contentId = null) {
    if (!item) return '';
    const map = item.raw?.contents;
    if (map && typeof map === 'object' && !Array.isArray(map)) {
      const cid = (contentId && map[contentId]) ? contentId : (item.defaultContentId || Object.keys(map)[0] || '');
      if (cid && map[cid] && map[cid].caption) return String(map[cid].caption);
    }
    return String(item.caption || item.raw?.caption || '');
  }

  function parseTargetIdJs(targetId) {
    const s = String(targetId || '').trim();
    if (!s) return ['', ''];
    const slash = s.indexOf('/');
    if (slash < 0) return [s, ''];
    return [s.slice(0, slash), s.slice(slash + 1)];
  }

  function encodeTargetUrl(targetId) {
    const [pid, cid] = parseTargetIdJs(targetId);
    if (!pid) return '';
    return cid ? `${encodeURIComponent(pid)}/${encodeURIComponent(cid)}` : encodeURIComponent(pid);
  }

  function restoreSelection(prev) {
    if (!state.site) return;
    if (prev.type === 'content') {
      const [prevPid] = parseTargetIdJs(prev.id);
      const idx = state.site.contents.findIndex(c => getPageId(c) === prevPid && prevPid !== '');
      if (idx >= 0) {
        state.selected = { type: 'content', index: idx, id: prevPid };
        state.activePreviewContentId = state.activePreviewContentId || prevPid;
        return;
      }
      if (state.site.contents[prev.index]) {
        const pid = getPageId(state.site.contents[prev.index]);
        state.selected = { type: 'content', index: prev.index, id: pid };
        state.activePreviewContentId = pid || null;
        return;
      }
    } else if (prev.type === 'group') {
      const idx = state.site.groups.findIndex(g => (g.groupid || '') === prev.id && prev.id !== '');
      if (idx >= 0) {
        state.selected = { type: 'group', index: idx, id: prev.id };
        state.activePreviewContentId = resolveRepresentativeContentId(state.site.groups[idx]);
        return;
      }
      if (state.site.groups[prev.index]) {
        const g = state.site.groups[prev.index];
        state.selected = { type: 'group', index: prev.index, id: g.groupid || '' };
        state.activePreviewContentId = resolveRepresentativeContentId(g);
        return;
      }
    }
    pickInitialSelection();
  }

  function pickInitialSelection() {
    if (!state.site) return;
    const topIdx = state.site.contents.findIndex(c => getPageId(c) === 'top');
    if (topIdx >= 0) {
      selectContent(topIdx, false);
    } else if (state.site.contents.length > 0) {
      selectContent(0, false);
    } else if (state.site.groups.length > 0) {
      selectGroup(0, false);
    }
  }

  function resolveRepresentativeContentId(group) {
    if (!group || !state.site) return null;
    const url = String(group.url || '');
    const m = url.match(/mgh:CONTENT\b(?=[^>]*\btype\s*=\s*(?:"url"|'url'|url\b))[^>]*(?:\btarget\s*=\s*(?:"([^"]+)"|'([^']+)'|([^\s>]+)))/i);
    const matchedUrl = m ? (m[1] || m[2] || m[3] || '') : '';
    if (matchedUrl) {
      return matchedUrl;
    }
    const first = state.site.contents.find(c => c.raw.groupid === group.groupid && getPageId(c));
    return first ? getPageId(first) : null;
  }

  // ---- Tree rendering (tolerant to malformed group hierarchy) ----
  function buildTreeItems() {
    const groups = state.site?.groups || [];
    const contents = state.site?.contents || [];
    const diagByGroup = new Map();
    const diagByContent = new Map();

    for (const item of (state.site?.check?.items || [])) {
      if (item.scope === 'group' || item.scope === 'route') {
        const prev = diagByGroup.get(item.rowIndex);
        if (!prev || item.severity === 'error') diagByGroup.set(item.rowIndex, item.severity);
      } else if (item.scope === 'content') {
        const prev = diagByContent.get(item.rowIndex);
        if (!prev || item.severity === 'error') diagByContent.set(item.rowIndex, item.severity);
      }
    }

    const contentsByGroup = new Map();
    const orphanContents = [];
    const groupIdSet = new Set(groups.map(g => g.groupid || ''));

    contents.forEach((c, idx) => {
      const gid = c.raw.groupid || '';
      if (gid && groupIdSet.has(gid)) {
        if (!contentsByGroup.has(gid)) contentsByGroup.set(gid, []);
        contentsByGroup.get(gid).push({ c, idx });
      } else {
        orphanContents.push({ c, idx });
      }
    });

    const query = state.treeQuery.trim().toLowerCase();
    const rows = [];
    let hiddenAboveLevel = null;

    function getGroupCaption(g) {
      if (!g) return '';
      if (g.caption) return String(g.caption);
      const map = (g.contents && typeof g.contents === 'object' && !Array.isArray(g.contents)) ? g.contents : null;
      if (map) {
        const firstKey = Object.keys(map)[0];
        if (firstKey && map[firstKey] && map[firstKey].caption) {
          return String(map[firstKey].caption);
        }
      }
      return '';
    }

    groups.forEach((g, gIdx) => {
      const level = Number.isFinite(Number(g.level)) ? Math.max(0, Number(g.level)) : 0;
      const gid = g.groupid || '';
      const groupKey = `${gIdx}:${gid}`;
      const childContents = contentsByGroup.get(gid) || [];
      const gCap = getGroupCaption(g);
      const allGroupCaps = [gCap];
      if (g.contents && typeof g.contents === 'object' && !Array.isArray(g.contents)) {
        for (const entry of Object.values(g.contents)) {
          if (entry && entry.caption) allGroupCaps.push(String(entry.caption));
        }
      }

      const groupMatches = !query || gid.toLowerCase().includes(query) || allGroupCaps.some(c => c.toLowerCase().includes(query));
      const matchingContents = query
        ? childContents.filter(({ c }) =>
            getPageId(c).toLowerCase().includes(query) ||
            getPageCaption(c).toLowerCase().includes(query))
        : childContents;

      if (!query) {
        if (hiddenAboveLevel !== null && level > hiddenAboveLevel) {
          return;
        }
        hiddenAboveLevel = null;
      }

      const isCollapsed = !query && state.collapsedGroups.has(groupKey);
      const nextGroup = groups[gIdx + 1];
      const hasChildGroup = nextGroup && Number(nextGroup.level) > level;
      const hasChildren = hasChildGroup || (!state.treeGroupsOnly && childContents.length > 0);

      if (!query || groupMatches || matchingContents.length > 0) {
        rows.push({
          type: 'group',
          index: gIdx,
          id: gid,
          key: groupKey,
          level,
          label: gCap || gid || '(無名グループ)',
          hasChildren,
          collapsed: isCollapsed,
          diag: diagByGroup.get(gIdx) || null,
        });
      }

      if (isCollapsed) {
        hiddenAboveLevel = level;
        return;
      }

      if (!state.treeGroupsOnly) {
        const toShow = query && !groupMatches ? matchingContents : childContents;
        for (const { c, idx } of toShow) {
          const pid = getPageId(c);
          const cap = getPageCaption(c);
          rows.push({
            type: 'content',
            index: idx,
            id: pid,
            level: level + 1,
            label: cap || pid || '(pageid未設定)',
            hiddenFlag: Boolean(c.raw.option && c.raw.option.hideInMenu === true),
            diag: diagByContent.get(idx) || null,
          });
        }
      }
    });

    if (orphanContents.length > 0 && !state.treeGroupsOnly) {
      for (const { c, idx } of orphanContents) {
        const pid = getPageId(c);
        const cap = getPageCaption(c);
        if (query && !pid.toLowerCase().includes(query) && !cap.toLowerCase().includes(query)) {
          continue;
        }
        rows.push({
          type: 'content',
          index: idx,
          id: pid,
          level: 0,
          label: `[所属不明] ${cap || pid || '(未設定)'}`,
          hiddenFlag: Boolean(c.raw.option && c.raw.option.hideInMenu === true),
          diag: diagByContent.get(idx) || 'error',
        });
      }
    }

    return rows;
  }

  function getTreeExpandToggleSvg(isCollapseAction) {
    if (isCollapseAction) {
      return `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <polyline points="7 4 12 9 17 4"/>
        <polyline points="7 20 12 15 17 20"/>
      </svg>`;
    }
    return `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
      <polyline points="7 15 12 20 17 15"/>
      <polyline points="7 9 12 4 17 9"/>
    </svg>`;
  }

  function getExpandablePageGroupKeys() {
    const groups = state.site?.groups || [];
    const contents = state.site?.contents || [];
    const contentCounts = new Map();
    for (const c of contents) {
      const gid = c.raw.groupid || '';
      if (gid) contentCounts.set(gid, (contentCounts.get(gid) || 0) + 1);
    }
    const keys = [];
    groups.forEach((g, gIdx) => {
      const level = Number.isFinite(Number(g.level)) ? Math.max(0, Number(g.level)) : 0;
      const gid = g.groupid || '';
      const nextGroup = groups[gIdx + 1];
      const hasChildGroup = Boolean(nextGroup && Number(nextGroup.level) > level);
      const hasChildren = hasChildGroup || (!state.treeGroupsOnly && (contentCounts.get(gid) || 0) > 0);
      if (hasChildren) {
        keys.push(`${gIdx}:${gid}`);
      }
    });
    return keys;
  }

  function updatePageTreeExpandButton() {
    const btn = el.btnTreeExpandToggle;
    if (!btn) return;
    const keys = getExpandablePageGroupKeys();
    const isSearching = state.treeQuery.trim() !== '';
    const anyExpanded = keys.some(k => !state.collapsedGroups.has(k));
    const label = anyExpanded ? t('tree.collapseAll') : t('tree.expandAll');
    btn.innerHTML = getTreeExpandToggleSvg(anyExpanded);
    btn.title = label;
    btn.setAttribute('aria-label', label);
    btn.disabled = keys.length === 0 || isSearching;
  }

  function togglePageTreeExpandAll() {
    const keys = getExpandablePageGroupKeys();
    if (keys.length === 0) return;
    const anyExpanded = keys.some(k => !state.collapsedGroups.has(k));
    if (anyExpanded) {
      for (const k of keys) state.collapsedGroups.add(k);
    } else {
      state.collapsedGroups.clear();
    }
    renderTree();
  }

  function renderTree() {
    updatePageTreeExpandButton();
    const rows = buildTreeItems();
    if (rows.length === 0) {
      el.treeContainer.innerHTML = '<div class="empty-state">一致するノードがありません。</div>';
      return;
    }
    const html = rows.map(r => {
      const isSelected = state.selected && state.selected.type === r.type && state.selected.index === r.index;
      const indent = 8 + r.level * 14;
      const diagHtml = r.diag === 'error'
        ? '<span class="tree-diag-err" title="エラーあり">!</span>'
        : r.diag === 'warning'
          ? '<span class="tree-diag-warn" title="警告あり">▲</span>'
          : '';
      if (r.type === 'group') {
        const toggle = r.hasChildren
          ? `<span class="tree-toggle" data-toggle="${esc(r.key)}">${r.collapsed ? '▶' : '▼'}</span>`
          : '<span class="tree-toggle"></span>';
        return `<div class="tree-node ${isSelected ? 'selected' : ''}" style="padding-left:${indent}px" data-type="group" data-index="${r.index}">
          ${toggle}<span class="tree-icon">📁</span>
          <span class="tree-label" title="${esc(r.label)} (${esc(r.id)})">${esc(r.label)} <span class="tree-id">${esc(r.id)}</span></span>
          ${diagHtml}
        </div>`;
      }
      const hiddenBadge = r.hiddenFlag ? '<span class="tree-flag">非表示</span>' : '';
      return `<div class="tree-node ${isSelected ? 'selected' : ''}" style="padding-left:${indent + 16}px" data-type="content" data-index="${r.index}">
        <span class="tree-icon">📄</span>
        <span class="tree-label" title="${esc(r.label)} (${esc(r.id)})">${esc(r.label)} <span class="tree-id">${esc(r.id)}</span></span>
        ${hiddenBadge}${diagHtml}
      </div>`;
    }).join('');
    el.treeContainer.innerHTML = html;
  }

  function selectGroup(index, switchToPage = true) {
    const g = state.site?.groups?.[index];
    if (!g) return;
    state.selected = { type: 'group', index, id: g.groupid || '' };
    state.detailEditMode = false;
    state.detailDirty = false;
    state.activePreviewContentId = resolveRepresentativeContentId(g);
    renderTree();
    renderDetail();
    if (switchToPage) {
      setRightView('page');
      refreshPagePreview();
    }
  }

  function selectContent(index, switchToPage = true, explicitContentId = '') {
    const c = state.site?.contents?.[index];
    if (!c) return;
    const pid = getPageId(c);
    const targetId = (pid && explicitContentId) ? `${pid}/${explicitContentId}` : pid;
    state.selected = { type: 'content', index, id: pid };
    state.detailEditMode = false;
    state.detailDirty = false;
    state.activePreviewContentId = targetId || null;
    renderTree();
    renderDetail();
    if (switchToPage) {
      setRightView('page');
      refreshPagePreview();
    }
  }

  function selectContentById(targetId, switchToPage = true) {
    if (!state.site || !targetId) return false;
    const [pid, cid] = parseTargetIdJs(targetId);
    const idx = state.site.contents.findIndex(c => getPageId(c) === pid);
    if (idx < 0) return false;
    selectContent(idx, switchToPage, cid);
    return true;
  }

  function selectGroupById(groupId, switchToPage = true) {
    if (!state.site || !groupId) return false;
    const idx = state.site.groups.findIndex(g => g.groupid === groupId);
    if (idx < 0) return false;
    selectGroup(idx, switchToPage);
    return true;
  }

  // ---- Detail pane ----
  function renderDetail() {
    if (!state.selected || !state.site) {
      el.detailTitle.textContent = t('detail.title');
      el.detailActions.innerHTML = '';
      el.detailContainer.innerHTML = `<div class="empty-state">${esc(t('detail.empty'))}</div>`;
      return;
    }
    if (state.selected.type === 'content') {
      const item = state.site.contents[state.selected.index];
      if (!item) return;
      if (state.detailEditMode) {
        renderContentForm(item.raw, state.selected.index);
        return;
      }
      renderContentDetail(item, state.selected.index);
    } else {
      const g = state.site.groups[state.selected.index];
      if (!g) return;
      if (state.detailEditMode) {
        renderGroupForm(g, state.selected.index);
        return;
      }
      renderGroupDetail(g, state.selected.index);
    }
  }

  function renderRefSection(title, refs, kindLabel) {
    if (!refs || refs.length === 0) return '';
    const items = refs.map(r => {
      const statusHtml = r.exists
        ? ''
        : `<span class="ref-missing">${esc(t('detail.missing'))}</span><button type="button" class="btn btn-xs" data-create-asset="${esc(r.resolved)}">${esc(t('detail.create'))}</button>`;
      const tag = r.fromTemplate ? `<span class="badge badge-muted">${esc(t('detail.fromTemplate'))}</span>` : '';
      return `<li class="ref-item">
        <a class="ref-link" href="#" data-open-asset="${esc(r.resolved)}" title="${esc(r.raw)} -> ${esc(r.resolved)}">
          <span class="ref-key">${esc(r.key)}:</span>${esc(r.resolved)}
        </a>
        ${tag}${statusHtml}
      </li>`;
    }).join('');
    return `<div class="section-heading">${esc(title)}</div><ul class="ref-list" data-kind="${esc(kindLabel)}">${items}</ul>`;
  }

  function renderContentDetail(item, index) {
    const raw = item.raw;
    const pid = getPageId(item);
    if (pid) {
      el.detailTitle.innerHTML = `<a href="#" class="detail-title-link" id="link-detail-page" title="${esc(t('detail.openPageTitle'))}">${esc(t('detail.contentPrefix', { id: pid }))}</a>`;
      const link = document.getElementById('link-detail-page');
      if (link) {
        link.addEventListener('click', (ev) => {
          ev.preventDefault();
          state.activePreviewContentId = pid;
          setRightView('page');
          refreshPagePreview();
        });
      }
    } else {
      el.detailTitle.textContent = t('detail.contentPrefix', { id: t('detail.unset') });
    }
    el.detailActions.innerHTML = `
      <button type="button" class="btn btn-xs" id="btn-move-up" title="${esc(t('detail.moveUp'))}">↑</button>
      <button type="button" class="btn btn-xs" id="btn-move-down" title="${esc(t('detail.moveDown'))}">↓</button>
      <button type="button" class="btn btn-xs btn-primary" id="btn-edit-node">${esc(t('detail.edit'))}</button>
      <button type="button" class="btn btn-xs btn-danger" id="btn-delete-node">${esc(t('detail.delete'))}</button>
    `;

    const hideInMenu = Boolean(raw.option && raw.option.hideInMenu === true);
    const optLabel = hideInMenu ? 'hideInMenu: true' : 'hideInMenu: false';
    const contentsMap = (raw.contents && typeof raw.contents === 'object' && !Array.isArray(raw.contents)) ? raw.contents : {};
    const defaultCid = item.defaultContentId || Object.keys(contentsMap)[0] || '';
    const patternEntries = Object.entries(contentsMap);
    const patternsHtml = patternEntries.length > 0
      ? `<div class="section-heading">コンテンツパターン (${patternEntries.length})</div>
         <div class="child-content-list">${patternEntries.map(([cid, entry]) => {
           const isDef = cid === defaultCid;
           const cap = entry?.caption || '';
           const badge = isDef ? ' <span class="badge">default</span>' : '';
           return `<button type="button" class="child-content-btn" data-preview-pattern="${esc(cid)}">
             <span><code>${esc(cid)}</code>${badge} ${esc(cap)}</span>
             <span class="tree-id">${esc(entry?.lastupd || '')}</span>
           </button>`;
         }).join('')}</div>`
      : '';

    el.detailContainer.innerHTML = `
      <table class="kv-table">
        <tr><th>pageid</th><td><code>${esc(pid)}</code></td></tr>
        <tr><th>groupid</th><td><code>${esc(raw.groupid || '')}</code></td></tr>
        <tr><th>option / width</th><td>option=${esc(optLabel)}, width=${esc(raw.width ?? 200)}</td></tr>
      </table>
      ${patternsHtml}
      ${renderRefSection(t('detail.secTemplate'), Array.isArray(item.refs.templates) ? item.refs.templates : (item.refs.template ? [item.refs.template] : []), 'template')}
      ${renderRefSection(t('detail.secContents'), item.refs.contents, 'content')}
      ${renderRefSection(t('detail.secImports'), item.refs.imports || [], 'import')}
      ${renderRefSection(t('detail.secBanners'), item.refs.banners, 'banner')}
    `;
    el.detailContainer.querySelectorAll('[data-preview-pattern]').forEach(btn => {
      btn.addEventListener('click', () => {
        const cid = btn.getAttribute('data-preview-pattern') || '';
        state.activePreviewContentId = cid ? `${pid}/${cid}` : pid;
        setRightView('page');
        refreshPagePreview();
      });
    });
    bindDetailActionButtons('content', index);
  }

  function renderGroupDetail(g, index) {
    el.detailTitle.textContent = t('detail.groupPrefix', { id: g.groupid || t('detail.unset') });
    const isRoot = g.groupid === 'root' && Number(g.level) === 0;
    el.detailActions.innerHTML = `
      ${isRoot ? '' : `<button type="button" class="btn btn-xs" id="btn-move-up" title="${esc(t('detail.moveUp'))}">↑</button>`}
      ${isRoot ? '' : `<button type="button" class="btn btn-xs" id="btn-move-down" title="${esc(t('detail.moveDown'))}">↓</button>`}
      <button type="button" class="btn btn-xs btn-primary" id="btn-edit-node">${esc(t('detail.edit'))}</button>
      ${isRoot ? '' : `<button type="button" class="btn btn-xs btn-danger" id="btn-delete-node">${esc(t('detail.delete'))}</button>`}
    `;

    const known = new Set(['level', 'parent', 'groupid', 'caption', 'option', 'width', 'url', 'target', 'contents']);
    const customRows = Object.entries(g)
      .filter(([k]) => !known.has(k))
      .map(([k, v]) => `<tr><th>${esc(k)}</th><td>${esc(v)}</td></tr>`).join('');

    const gContentsMap = (g.contents && typeof g.contents === 'object' && !Array.isArray(g.contents)) ? g.contents : {};
    const gPatternEntries = Object.entries(gContentsMap);
    const gPatternsHtml = gPatternEntries.length > 0
      ? `<div class="section-heading">コンテンツパターン (${gPatternEntries.length})</div>
         <table class="kv-table">${gPatternEntries.map(([cid, entry]) =>
           `<tr><th><code>${esc(cid)}</code></th><td>${esc(entry?.caption || '')}${entry?.width !== undefined && entry?.width !== '' ? ` <span class="tree-id">(width=${esc(entry.width)})</span>` : ''}</td></tr>`
         ).join('')}</table>`
      : '';

    const opt = (g.option && typeof g.option === 'object') ? g.option : {};
    const flags = [];
    if (opt.menuDropdown === true) flags.push('menuDropdown');
    if (opt.menuBarPages === true) flags.push('menuBarPages');
    if (opt.groupMenuPages === true) flags.push('groupMenuPages');

    const childItems = state.site.contents
      .map((c, idx) => ({ c, idx }))
      .filter(({ c }) => c.raw.groupid === g.groupid);

    const childHtml = childItems.length > 0
      ? `<div class="section-heading">所属ページ (${childItems.length}件)</div>
         <div class="child-content-list">${childItems.map(({ c, idx }) =>
           `<button type="button" class="child-content-btn" data-jump-content="${idx}">
             <span>📄 ${esc(getPageCaption(c) || getPageId(c) || '(未設定)')}</span>
             <span class="tree-id">${esc(getPageId(c))}</span>
           </button>`).join('')}</div>`
      : '';

    // 代表ページの参照ファイルリンクも表示
    const repId = resolveRepresentativeContentId(g);
    const [repPid] = parseTargetIdJs(repId);
    const repItem = repPid ? state.site.contents.find(c => getPageId(c) === repPid) : null;
    const repHtml = repItem ? `
      <div class="section-heading">代表ページ (${esc(repId)}) の参照ファイル</div>
      ${renderRefSection(t('detail.secTemplate'), Array.isArray(repItem.refs.templates) ? repItem.refs.templates : (repItem.refs.template ? [repItem.refs.template] : []), 'template')}
      ${renderRefSection(t('detail.secContents'), repItem.refs.contents, 'content')}
      ${renderRefSection(t('detail.secImports'), repItem.refs.imports || [], 'import')}
      ${renderRefSection(t('detail.secBanners'), repItem.refs.banners, 'banner')}
    ` : '';

    el.detailContainer.innerHTML = `
      <table class="kv-table">
        <tr><th>groupid</th><td><code>${esc(g.groupid || '')}</code> (level ${esc(g.level ?? '')})</td></tr>
        <tr><th>parent</th><td><code>${esc(g.parent || '(なし)')}</code></td></tr>
        <tr><th>caption</th><td>${esc(g.caption || (gPatternEntries[0]?.[1]?.caption || ''))}</td></tr>
        <tr><th>url / target</th><td><code>${esc(g.url || '')}</code> ${g.target ? `(${esc(g.target)})` : ''}</td></tr>
        <tr><th>option / width</th><td>${flags.length ? esc(flags.join(', ')) : 'なし'} / width=${esc(g.width ?? 0)}</td></tr>
        ${customRows}
      </table>
      ${gPatternsHtml}
      ${childHtml}
      ${repHtml}
    `;
    bindDetailActionButtons('group', index);
  }

  function bindDetailActionButtons(type, index) {
    document.getElementById('btn-edit-node')?.addEventListener('click', () => {
      state.detailEditMode = true;
      renderDetail();
    });
    document.getElementById('btn-move-up')?.addEventListener('click', () => moveNode(type, index, -1));
    document.getElementById('btn-move-down')?.addEventListener('click', () => moveNode(type, index, 1));
    document.getElementById('btn-delete-node')?.addEventListener('click', () => deleteNode(type, index));
  }

  async function moveNode(type, index, dir) {
    try {
      const endpoint = type === 'group' ? '/api/table/groups' : '/api/table/contents';
      const res = await api(endpoint, { method: 'PATCH', body: JSON.stringify({ index, move: dir }) });
      state.site = res.site;
      restoreSelection(state.selected);
      renderTree();
      renderDetail();
      renderDiag(state.site.check);
      showToast(t('toast.reordered'));
    } catch (e) {
      showToast(e.message, true);
    }
  }

  async function deleteNode(type, index) {
    const confirmMsg = type === 'group' ? t('confirm.deleteGroup') : t('confirm.deleteContent');
    if (!(await showConfirmModal(confirmMsg, { danger: true }))) return;
    try {
      const endpoint = type === 'group' ? '/api/table/groups' : '/api/table/contents';
      const res = await api(endpoint, { method: 'DELETE', body: JSON.stringify({ index }) });
      state.site = res.site;
      state.selected = null;
      pickInitialSelection();
      renderTree();
      renderDetail();
      renderDiag(state.site.check);
      refreshPagePreview();
      showToast(t('toast.deleted'));
    } catch (e) {
      showToast(e.message, true);
    }
  }

  function getGroupDisplayCaption(g) {
    if (!g) return '';
    if (g.caption) return String(g.caption);
    const map = (g.contents && typeof g.contents === 'object' && !Array.isArray(g.contents)) ? g.contents : null;
    if (map) {
      const firstKey = Object.keys(map)[0];
      if (firstKey && map[firstKey] && map[firstKey].caption) return String(map[firstKey].caption);
    }
    return '';
  }

  function renderGroupPatternRow(cid, entry) {
    const cap = entry?.caption ?? '';
    const w = entry?.width ?? '';
    return `<div class="kv-row group-pattern-row" data-group-pattern-row style="display:grid;grid-template-columns:90px 1fr 78px auto;gap:6px;margin-bottom:6px;align-items:center;">
      <input class="input input-sm" data-gp-cid value="${esc(cid || '')}" placeholder="en">
      <input class="input input-sm" data-gp-caption value="${esc(cap)}" placeholder="caption (表示名)">
      <input class="input input-sm" data-gp-width type="number" min="0" value="${esc(w)}" placeholder="width">
      <button type="button" class="btn btn-xs btn-danger" onclick="this.parentElement.remove()">削除</button>
    </div>`;
  }

  // ---- Group / Content Edit Forms ----
  function renderGroupForm(g, index) {
    const isNew = index === null;
    const opt = (g.option && typeof g.option === 'object') ? g.option : {};
    const known = new Set(['level', 'parent', 'groupid', 'caption', 'option', 'width', 'url', 'target', 'contents']);
    const extras = Object.entries(g).filter(([k]) => !known.has(k));
    const gPatterns = (g.contents && typeof g.contents === 'object' && !Array.isArray(g.contents))
      ? Object.entries(g.contents)
      : [];
    const groupOptions = (state.site?.groups || []).map(x => `<option value="${esc(x.groupid || '')}" ${x.groupid === g.parent ? 'selected' : ''}>${esc(x.groupid || '')} (${esc(getGroupDisplayCaption(x))})</option>`).join('');

    el.detailTitle.textContent = isNew ? 'グループ新規追加' : `グループ編集: ${g.groupid || ''}`;
    el.detailActions.innerHTML = '';
    el.detailContainer.innerHTML = `
      <form id="node-form" class="form-grid">
        <div class="form-row">
          <div class="form-field"><label>groupid (必須)</label><input class="input" name="groupid" required value="${esc(g.groupid || '')}"></div>
          <div class="form-field"><label>level</label><input class="input" name="level" type="number" min="0" value="${esc(g.level ?? 1)}"></div>
        </div>
        <div class="form-field">
          <label>parent (親グループ)</label>
          <select class="select" name="parent">
            <option value="">(なし / root)</option>
            ${groupOptions}
          </select>
        </div>
        <div class="form-field"><label>caption (表示名)</label><input class="input" name="caption" value="${esc(g.caption || '')}"></div>
        <div class="form-field"><label>url</label><input class="input" name="url" value="${esc(g.url || '')}" placeholder="<!-- mgh:CONTENT type=&quot;url&quot; target=&quot;top&quot; -->"></div>
        <div class="form-row">
          <div class="form-field"><label>target</label><input class="input" name="target" value="${esc(g.target || '')}" placeholder="_top"></div>
          <div class="form-field"><label>width (px)</label><input class="input" name="width" type="number" min="0" value="${esc(g.width ?? '')}"></div>
        </div>
        <div class="form-field">
          <label>option (true / false)</label>
          <div class="checkbox-group">
            <label class="checkbox-inline"><input type="checkbox" name="menuDropdown" ${opt.menuDropdown === true ? 'checked' : ''}> menuDropdown: メニューバーのドロップダウン有効</label>
            <label class="checkbox-inline"><input type="checkbox" name="menuBarPages" ${opt.menuBarPages === true ? 'checked' : ''}> menuBarPages: メニューバーに所属ページ表示</label>
            <label class="checkbox-inline"><input type="checkbox" name="groupMenuPages" ${opt.groupMenuPages === true ? 'checked' : ''}> groupMenuPages: グループメニューに所属ページ表示</label>
          </div>
        </div>
        <div class="form-field">
          <label>コンテンツパターン別表示名 (contents, 任意)</label>
          <div id="group-pattern-list">${gPatterns.map(([cid, entry]) => renderGroupPatternRow(cid, entry)).join('')}</div>
          <button type="button" class="btn btn-xs" id="btn-add-group-pattern">+ パターン追加</button>
        </div>
        <div class="form-field">
          <label>追加キー (mgh:GROUP type="value" 用)</label>
          <div id="extra-kv-list">${extras.map(([k, v]) => renderExtraKvRow(k, v)).join('')}</div>
          <button type="button" class="btn btn-xs" id="btn-add-kv">+ キー追加</button>
        </div>
        <div class="form-footer">
          <button type="button" class="btn btn-sm" id="btn-cancel-form">キャンセル</button>
          <button type="submit" class="btn btn-sm btn-primary">保存</button>
        </div>
      </form>
    `;

    const form = document.getElementById('node-form');
    form.addEventListener('input', () => { state.detailDirty = true; });
    document.getElementById('btn-add-group-pattern').addEventListener('click', () => {
      document.getElementById('group-pattern-list').insertAdjacentHTML('beforeend', renderGroupPatternRow('', {}));
      state.detailDirty = true;
    });
    document.getElementById('btn-add-kv').addEventListener('click', () => {
      document.getElementById('extra-kv-list').insertAdjacentHTML('beforeend', renderExtraKvRow('', ''));
      state.detailDirty = true;
    });
    document.getElementById('btn-cancel-form').addEventListener('click', () => {
      state.detailEditMode = false;
      state.detailDirty = false;
      renderDetail();
    });
    form.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      const fd = new FormData(form);
      const option = {
        menuDropdown: Boolean(fd.get('menuDropdown')),
        menuBarPages: Boolean(fd.get('menuBarPages')),
        groupMenuPages: Boolean(fd.get('groupMenuPages')),
      };
      const record = {
        level: Number(fd.get('level') || 0),
        parent: String(fd.get('parent') || ''),
        groupid: String(fd.get('groupid') || '').trim(),
        caption: String(fd.get('caption') || ''),
        option,
        url: String(fd.get('url') || ''),
        target: String(fd.get('target') || ''),
      };
      if (String(fd.get('width') || '').trim() !== '') record.width = Number(fd.get('width'));
      const gContents = {};
      form.querySelectorAll('[data-group-pattern-row]').forEach(row => {
        const cid = String(row.querySelector('[data-gp-cid]')?.value || '').trim();
        if (!cid) return;
        const entry = {};
        const cap = String(row.querySelector('[data-gp-caption]')?.value || '');
        if (cap !== '') entry.caption = cap;
        const wStr = String(row.querySelector('[data-gp-width]')?.value || '').trim();
        if (wStr !== '') entry.width = Number(wStr);
        gContents[cid] = entry;
      });
      if (Object.keys(gContents).length > 0) {
        record.contents = gContents;
        if (record.caption === '') delete record.caption;
      }
      collectExtraKv(form, record);
      try {
        const res = await api('/api/table/groups', {
          method: 'POST',
          body: JSON.stringify({ index, group: record }),
        });
        state.site = res.site;
        state.detailEditMode = false;
        state.detailDirty = false;
        selectGroupById(record.groupid, true);
        renderDiag(state.site.check);
        showToast(t('toast.groupSaved'));
      } catch (e) {
        showToast(e.message, true);
      }
    });
  }

  function renderContentPatternBlock(cid, entry, isDefault) {
    const known = new Set(['caption', 'default', 'lastupd', 'option', 'width']);
    const extras = Object.entries(entry || {}).filter(([k]) => !known.has(k));
    if (extras.length === 0) extras.push(['content1', '']);
    return `<div class="pattern-card" data-pattern-card style="border:1px solid var(--border);border-radius:6px;padding:8px;margin-bottom:8px;">
      <div class="form-row" style="align-items:center;">
        <div class="form-field"><label>contentid (キー)</label><input class="input input-sm" data-pattern-id required value="${esc(cid)}" placeholder="ja"></div>
        <label class="checkbox-inline" style="margin-top:16px;"><input type="radio" name="default_pattern" data-pattern-default ${isDefault ? 'checked' : ''}> default</label>
        <button type="button" class="btn btn-xs btn-danger" data-remove-pattern style="margin-top:16px;">削除</button>
      </div>
      <div class="form-row">
        <div class="form-field"><label>caption (表示名)</label><input class="input input-sm" data-pattern-caption value="${esc(entry?.caption || '')}"></div>
        <div class="form-field"><label>lastupd</label><input class="input input-sm" data-pattern-lastupd value="${esc(entry?.lastupd || '')}" placeholder="2026/12/11"></div>
      </div>
      <div class="form-field">
        <label>本文・バナー・追加キー (content1 / banner1 / 独自キー)</label>
        <div data-pattern-kv-list>${extras.map(([k, v]) => renderExtraKvRow(k, v, true)).join('')}</div>
        <button type="button" class="btn btn-xs" data-add-pattern-kv>+ キー追加</button>
      </div>
    </div>`;
  }

  function renderContentForm(c, index) {
    const isNew = index === null;
    const pid = c.pageid || c.contentid || '';
    const opt = (c.option && typeof c.option === 'object') ? c.option : {};
    const groupOptions = (state.site?.groups || []).map(x => `<option value="${esc(x.groupid || '')}" ${x.groupid === c.groupid ? 'selected' : ''}>${esc(x.groupid || '')} (${esc(getGroupDisplayCaption(x))})</option>`).join('');

    let patterns = [];
    if (c.contents && typeof c.contents === 'object' && !Array.isArray(c.contents)) {
      patterns = Object.entries(c.contents);
    }
    if (patterns.length === 0) {
      patterns = [['ja', { caption: '', default: true, lastupd: new Date().toISOString().slice(0, 10).replace(/-/g, '/'), content1: '' }]];
    }
    const hasExplicitDefault = patterns.some(([, e]) => e && e.default === true);

    el.detailTitle.textContent = isNew ? 'ページ新規追加' : `ページ編集: ${pid}`;
    el.detailActions.innerHTML = '';
    el.detailContainer.innerHTML = `
      <form id="node-form" class="form-grid">
        <div class="form-row">
          <div class="form-field"><label>pageid (必須)</label><input class="input" name="pageid" required value="${esc(pid)}"></div>
          <div class="form-field"><label>groupid (必須)</label><select class="select" name="groupid" required>${groupOptions}</select></div>
        </div>
        <div class="form-field"><label>template (必須)</label><input class="input" name="template" list="datalist-templates" required value="${esc(c.template || '')}" placeholder="\${template}/page.html"></div>
        <div class="form-row">
          <div class="form-field"><label>templateTablet (任意)</label><input class="input" name="templateTablet" list="datalist-templates" value="${esc(c.templateTablet || '')}" placeholder="./template/tablet/page.html"></div>
          <div class="form-field"><label>templateMobile (任意)</label><input class="input" name="templateMobile" list="datalist-templates" value="${esc(c.templateMobile || '')}" placeholder="./template/mobile/page.html"></div>
        </div>
        <div class="form-row">
          <div class="form-field"><label>width (px)</label><input class="input" name="width" type="number" min="0" value="${esc(c.width ?? '')}"></div>
          <label class="checkbox-inline" style="margin-top:20px;"><input type="checkbox" name="hideInMenu" ${opt.hideInMenu === true ? 'checked' : ''}> hideInMenu: メニュー一覧から隠す</label>
        </div>
        <div class="form-field">
          <label>コンテンツパターン (contents)</label>
          <div id="pattern-list">${patterns.map(([cid, entry], i) => renderContentPatternBlock(cid, entry, hasExplicitDefault ? (entry?.default === true) : (i === 0))).join('')}</div>
          <button type="button" class="btn btn-xs" id="btn-add-pattern">+ コンテンツパターン追加</button>
        </div>
        <div class="form-footer">
          <button type="button" class="btn btn-sm" id="btn-cancel-form">キャンセル</button>
          <button type="submit" class="btn btn-sm btn-primary">保存</button>
        </div>
      </form>
    `;

    const form = document.getElementById('node-form');
    const patternList = document.getElementById('pattern-list');
    form.addEventListener('input', () => { state.detailDirty = true; });
    patternList.addEventListener('click', (ev) => {
      const addKvBtn = ev.target.closest('[data-add-pattern-kv]');
      if (addKvBtn) {
        const list = addKvBtn.closest('[data-pattern-card]')?.querySelector('[data-pattern-kv-list]');
        if (list) list.insertAdjacentHTML('beforeend', renderExtraKvRow('', '', true));
        state.detailDirty = true;
        return;
      }
      const removeBtn = ev.target.closest('[data-remove-pattern]');
      if (removeBtn) {
        if (patternList.querySelectorAll('[data-pattern-card]').length <= 1) {
          showToast('コンテンツパターンは最低 1 つ必要です。', true);
          return;
        }
        removeBtn.closest('[data-pattern-card]')?.remove();
        state.detailDirty = true;
      }
    });
    document.getElementById('btn-add-pattern').addEventListener('click', () => {
      patternList.insertAdjacentHTML('beforeend', renderContentPatternBlock('', { caption: '', lastupd: new Date().toISOString().slice(0, 10).replace(/-/g, '/'), content1: '' }, false));
      state.detailDirty = true;
    });
    document.getElementById('btn-cancel-form').addEventListener('click', () => {
      state.detailEditMode = false;
      state.detailDirty = false;
      renderDetail();
    });
    form.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      const fd = new FormData(form);
      const contentsMap = {};
      patternList.querySelectorAll('[data-pattern-card]').forEach(card => {
        const cid = card.querySelector('[data-pattern-id]')?.value.trim() || '';
        if (!cid) return;
        const entry = {};
        const cap = card.querySelector('[data-pattern-caption]')?.value ?? '';
        if (cap !== '') entry.caption = cap;
        if (card.querySelector('[data-pattern-default]')?.checked) entry.default = true;
        const lastupd = card.querySelector('[data-pattern-lastupd]')?.value.trim() || '';
        if (lastupd !== '') entry.lastupd = lastupd;
        card.querySelectorAll('.kv-editor-row').forEach(row => {
          const k = row.querySelector('[data-kv-key]')?.value.trim() || '';
          const v = row.querySelector('[data-kv-val]')?.value ?? '';
          if (k !== '') entry[k] = v;
        });
        contentsMap[cid] = entry;
      });
      const record = {
        groupid: String(fd.get('groupid') || '').trim(),
        pageid: String(fd.get('pageid') || '').trim(),
        template: String(fd.get('template') || '').trim(),
        contents: contentsMap,
      };
      const templateTablet = String(fd.get('templateTablet') || '').trim();
      if (templateTablet !== '') record.templateTablet = templateTablet;
      const templateMobile = String(fd.get('templateMobile') || '').trim();
      if (templateMobile !== '') record.templateMobile = templateMobile;
      const hideInMenu = Boolean(fd.get('hideInMenu'));
      if (hideInMenu || c.option !== undefined) {
        record.option = { hideInMenu };
      }
      if (String(fd.get('width') || '').trim() !== '') record.width = Number(fd.get('width'));
      try {
        const res = await api('/api/table/contents', {
          method: 'POST',
          body: JSON.stringify({ index, content: record }),
        });
        state.site = res.site;
        state.detailEditMode = false;
        state.detailDirty = false;
        selectContentById(record.pageid, true);
        renderDiag(state.site.check);
        showToast(t('toast.contentSaved'));
      } catch (e) {
        showToast(e.message, true);
      }
    });
  }

  function renderExtraKvRow(key, val, withSuggest = false) {
    const listAttr = withSuggest ? 'list="datalist-contents"' : '';
    return `<div class="kv-editor-row">
      <input class="input input-sm" style="width:110px;flex-shrink:0" data-kv-key value="${esc(key)}" placeholder="キー名">
      <input class="input input-sm" ${listAttr} data-kv-val value="${esc(val)}" placeholder="値 / ファイルパス">
      <button type="button" class="btn btn-xs" onclick="this.parentElement.remove()">×</button>
    </div>`;
  }

  function collectExtraKv(form, targetObj) {
    form.querySelectorAll('.kv-editor-row').forEach(row => {
      const k = row.querySelector('[data-kv-key]')?.value.trim() || '';
      const v = row.querySelector('[data-kv-val]')?.value ?? '';
      if (k !== '') targetObj[k] = v;
    });
  }

  // ---- Page Preview ----
  function setDocTitleText(targetEl, title) {
    if (!targetEl) return;
    const text = (title || '').trim();
    if (text) {
      targetEl.textContent = text;
      targetEl.title = text;
      targetEl.classList.remove('is-empty');
    } else {
      targetEl.textContent = t('preview.titleUnset');
      targetEl.title = '';
      targetEl.classList.add('is-empty');
    }
  }

  function extractHtmlTitle(html) {
    const m = String(html || '').match(/<title\b[^>]*>([\s\S]*?)<\/title>/i);
    if (!m) return '';
    const tmp = document.createElement('textarea');
    tmp.innerHTML = m[1];
    return tmp.value.replace(/\s+/g, ' ').trim();
  }

  async function refreshPagePreview() {
    const cid = state.activePreviewContentId;
    if (!cid) {
      el.pagePreviewTitle.textContent = t('page.title');
      el.pagePreviewSub.textContent = t('page.noTarget');
      el.pageRefBar?.classList.add('hidden');
      if (el.pageRefValue) {
        el.pageRefValue.textContent = '';
        el.pageRefValue.title = '';
      }
      el.pageDocTitleBar.classList.add('hidden');
      el.pageIframe.classList.add('hidden');
      el.mergedSource.classList.add('hidden');
      el.pageEmpty.classList.remove('hidden');
      el.linkOpenPreview.href = '#';
      return;
    }

    el.pageEmpty.classList.add('hidden');
    el.pageDocTitleBar.classList.remove('hidden');
    const [pid, explicitCid] = parseTargetIdJs(cid);
    const item = state.site?.contents?.find(c => getPageId(c) === pid);
    const cap = getPageCaption(item, explicitCid || null);
    el.pagePreviewTitle.textContent = cap || cid;
    el.pagePreviewSub.textContent = explicitCid ? `pageid=${pid} / contentid=${explicitCid}` : `pageid=${pid}`;
    const pageRefText = formatPageReference(cid, item?.raw?.groupid || '');
    if (el.pageRefBar && el.pageRefValue) {
      el.pageRefValue.textContent = pageRefText;
      el.pageRefValue.title = pageRefText;
      el.pageRefBar.classList.toggle('hidden', !pageRefText);
    }
    state.previewStamp = Date.now();
    el.pageDocFavicon.src = `${PREVIEW_ORIGIN}/preview/favicon.svg?_t=${state.previewStamp}`;
    const encodedTarget = encodeTargetUrl(cid);
    const activeDevice = state.previewDevice || 'pc';
    const deviceQs = activeDevice !== 'pc' ? `&device=${encodeURIComponent(activeDevice)}` : '';
    const linkDeviceQs = activeDevice !== 'pc' ? `?device=${encodeURIComponent(activeDevice)}` : '';
    const url = `${PREVIEW_ORIGIN}/preview/${encodedTarget}?_t=${state.previewStamp}${deviceQs}`;
    el.linkOpenPreview.href = `${PREVIEW_ORIGIN}/preview/${encodedTarget}${linkDeviceQs}`;

    if (state.showMergedSource) {
      el.pageIframe.classList.add('hidden');
      el.mergedSource.classList.remove('hidden');
      try {
        const res = await fetch(`/preview/${encodedTarget}?raw=1&_t=${state.previewStamp}${deviceQs}`);
        const html = await res.text();
        el.mergedSource.textContent = html;
        setDocTitleText(el.pageDocTitle, extractHtmlTitle(html));
      } catch (e) {
        el.mergedSource.textContent = '取得に失敗しました: ' + e.message;
        setDocTitleText(el.pageDocTitle, '');
      }
    } else {
      el.mergedSource.classList.add('hidden');
      el.pageIframe.classList.remove('hidden');
      el.pageIframe.src = url;
    }
  }

  // ---- Asset View / Edit ----
  async function openAsset(relPath, initialMode = null) {
    try {
      const data = await api(`/api/asset?path=${encodeURIComponent(relPath)}`);
      state.asset = data;
      state.assetDirty = false;
      el.assetDirty.classList.add('hidden');
      el.assetPathTitle.textContent = data.path;
      const wsRel = formatWorkspaceRelativePath(data.path);
      if (el.assetRelPath) {
        el.assetRelPath.textContent = wsRel;
        el.assetRelPath.title = wsRel;
      }
      const kindMap = {
        template: [t('asset.kindTemplate'), 'badge-template'],
        content: [t('asset.kindContent'), 'badge-content'],
        banner: [t('asset.kindBanner'), 'badge-banner'],
        css: ['CSS', 'badge-template'],
        js: ['JS', 'badge-banner'],
      };
      const [kLabel, kCls] = kindMap[data.kind] || ['HTML', 'badge-muted'];
      el.assetKindBadge.textContent = kLabel;
      el.assetKindBadge.className = 'badge ' + kCls;
      const isHtmlKind = data.kind === 'template' || data.kind === 'content' || data.kind === 'banner';
      el.assetModeTabs.classList.toggle('hidden', !isHtmlKind);
      el.markerToggleWrap.classList.toggle('hidden', data.kind !== 'template');

      if (data.docTypeWarning) {
        el.assetDoctypeWarn.textContent = data.docTypeWarning;
        el.assetDoctypeWarn.classList.remove('hidden');
      } else {
        el.assetDoctypeWarn.classList.add('hidden');
      }

      const initialText = data.content || (data.exists ? '' : defaultNewAssetTemplate(data.kind));
      setAssetEditorValue(initialText, data.path);
      if (!data.exists) {
        state.assetDirty = true;
        el.assetDirty.classList.remove('hidden');
      }

      const targetMode = !isHtmlKind ? 'source' : (initialMode || (data.exists ? state.assetMode : 'source'));
      setAssetMode(targetMode);
      setRightView('asset');
      if (isHtmlKind) {
        refreshAssetPreview();
      }
    } catch (e) {
      showToast(e.message, true);
    }
  }

  function defaultNewAssetTemplate(kind) {
    if (kind === 'banner') {
      return "<!DOCTYPE html>\n<html lang=\"ja\">\n<head>\n  <meta charset=\"utf-8\">\n  <title>バナー</title>\n</head>\n<body>\n<!-- mgh-st:BANNER -->\n<div>新しいバナー</div>\n<!-- mgh-ed:BANNER -->\n</body>\n</html>\n";
    }
    return "<!DOCTYPE html>\n<html lang=\"ja\">\n<head>\n  <meta charset=\"utf-8\">\n  <title>新規ページ</title>\n</head>\n<body>\n  <p>ここに本文を記述します。</p>\n</body>\n</html>\n";
  }

  function updateAssetSplitDirButton() {
    const btn = el.btnAssetSplitDir;
    if (!btn) return;
    const isVertical = state.assetSplitDir === 'vertical';
    const label = isVertical ? t('asset.splitHorizontal') : t('asset.splitVertical');
    btn.innerHTML = isVertical
      ? `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <rect x="3" y="3" width="18" height="18" rx="2"/>
          <line x1="12" y1="3" x2="12" y2="21"/>
        </svg>`
      : `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <rect x="3" y="3" width="18" height="18" rx="2"/>
          <line x1="3" y1="12" x2="21" y2="12"/>
        </svg>`;
    btn.title = label;
    btn.setAttribute('aria-label', label);
  }

  function resetAssetSplitSize() {
    if (!el.assetPreviewWrap) return;
    el.assetPreviewWrap.style.flex = '';
    el.assetPreviewWrap.style.width = '';
    el.assetPreviewWrap.style.height = '';
  }

  let assetFitRaf = 0;
  function scheduleAssetPreviewFit() {
    cancelAnimationFrame(assetFitRaf);
    assetFitRaf = requestAnimationFrame(() => applyAssetPreviewFit());
  }

  function applyAssetPreviewFit() {
    const iframe = el.assetIframe;
    const viewport = el.assetIframeViewport;
    if (!iframe || !viewport) return;

    iframe.style.transform = '';
    iframe.style.width = '100%';
    iframe.style.height = '100%';
    if (el.assetZoomBadge) el.assetZoomBadge.classList.add('hidden');

    if (state.assetMode !== 'split' || !el.chkAssetFit?.checked) {
      return;
    }
    const vw = viewport.clientWidth;
    const vh = viewport.clientHeight;
    if (vw <= 0 || vh <= 0) return;

    let contentWidth = lastAssetContentWidth;
    try {
      const doc = iframe.contentDocument;
      const win = iframe.contentWindow;
      if (doc && doc.body) {
        contentWidth = Math.max(
          doc.documentElement?.scrollWidth || 0,
          doc.body.scrollWidth || 0,
        );
        const scrollX = win ? win.scrollX : 0;
        const elems = doc.body.querySelectorAll('*');
        const limit = Math.min(elems.length, 400);
        for (let i = 0; i < limit; i++) {
          const rect = elems[i].getBoundingClientRect();
          if (rect.width > 0 && rect.height > 0) {
            const rightEdge = Math.ceil(rect.right + scrollX);
            if (rightEdge > contentWidth) contentWidth = rightEdge;
          }
        }
      }
    } catch (_) {
      // 別オリジンプレビュー時は postMessage で受け取った contentWidth を使用
    }

    if (contentWidth > vw + 2) {
      const scale = Math.max(0.25, Math.min(1, vw / contentWidth));
      iframe.style.width = `${Math.ceil(contentWidth)}px`;
      iframe.style.height = `${Math.ceil(vh / scale)}px`;
      iframe.style.transform = `scale(${scale})`;
      if (el.assetZoomBadge) {
        el.assetZoomBadge.textContent = `${Math.round(scale * 100)}%`;
        el.assetZoomBadge.classList.remove('hidden');
      }
    }
  }

  function setAssetMode(mode) {
    state.assetMode = mode;
    const isSplit = mode === 'split';
    const isVertical = state.assetSplitDir === 'vertical';
    el.assetStage.className = 'asset-stage mode-' + mode + (isSplit && isVertical ? ' split-vertical' : '');
    if (!isSplit) {
      resetAssetSplitSize();
    }
    el.assetModeTabs.querySelectorAll('.seg-btn').forEach(btn => {
      btn.classList.toggle('active', btn.dataset.mode === mode);
    });
    if (el.btnAssetSplitDir) {
      el.btnAssetSplitDir.classList.toggle('hidden', !isSplit);
      updateAssetSplitDirButton();
    }
    if (el.assetFitToggleWrap) {
      el.assetFitToggleWrap.classList.toggle('hidden', !isSplit);
    }
    if (el.resizerAssetSplit) {
      el.resizerAssetSplit.classList.toggle('hidden', !isSplit);
    }
    if (el.scrollSyncToggleWrap) {
      el.scrollSyncToggleWrap.classList.toggle('hidden', !isSplit);
    }
    if (el.invisiblesToggleWrap) {
      el.invisiblesToggleWrap.classList.toggle('hidden', mode === 'preview');
    }
    if (assetAce) {
      requestAnimationFrame(() => assetAce.resize());
    }
    scheduleAssetPreviewFit();
  }

  function refreshAssetPreview() {
    if (!state.asset) return;
    lastAssetContentWidth = 0;
    const markers = el.chkMghMarkers.checked ? '1' : '0';
    el.assetIframe.src = `${PREVIEW_ORIGIN}/preview/raw?path=${encodeURIComponent(state.asset.path)}&markers=${markers}&_t=${Date.now()}`;
  }

  async function saveCurrentAsset(force = false) {
    if (!state.asset) return;
    if (!force && state.assetSyntaxErrors.length > 0) {
      openSyntaxWarnModal(state.assetSyntaxErrors);
      return;
    }
    try {
      const res = await api('/api/asset', {
        method: 'PUT',
        body: JSON.stringify({ path: state.asset.path, content: getAssetEditorValue() }),
      });
      state.asset = res.asset;
      state.assetDirty = false;
      el.assetDirty.classList.add('hidden');
      if (res.asset.docTypeWarning) {
        el.assetDoctypeWarn.textContent = res.asset.docTypeWarning;
        el.assetDoctypeWarn.classList.remove('hidden');
      } else {
        el.assetDoctypeWarn.classList.add('hidden');
      }
      renderDiag(res.check);
      refreshAssetPreview();
      loadSite(true);
      loadAssetsList();
      if (state.siteFiles) loadSiteFiles(true);
      showToast(t('toast.assetSaved', { path: state.asset.path }));
    } catch (e) {
      showToast(e.message, true);
    }
  }

  // ---- Site File Explorer (File Tree, References, Create, Multi-Delete) ----
  function formatFileSize(bytes) {
    const n = Number(bytes || 0);
    if (n < 1024) return `${n} B`;
    if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KB`;
    return `${(n / (1024 * 1024)).toFixed(2)} MB`;
  }

  function formatMtime(ts) {
    if (!ts) return '-';
    const locale = i18n?.getLangMeta()?.locale || 'ja-JP';
    return new Date(ts * 1000).toLocaleString(locale);
  }

  function indexSiteFilesData(data) {
    const nodeMap = new Map();
    const dirs = [];
    const walk = (nodes) => {
      for (const n of (nodes || [])) {
        nodeMap.set(n.path, n);
        if (n.type === 'dir') {
          dirs.push(n.path);
          walk(n.children);
        }
      }
    };
    walk(data?.tree || []);
    state.fileNodesByPath = nodeMap;
    if (el.datalistSiteDirs) {
      el.datalistSiteDirs.innerHTML = dirs.map(d => `<option value="${esc(d)}">`).join('');
    }
  }

  async function loadSiteFiles(preserveState = true) {
    if (state.siteFilesLoading) return;
    const prevScroll = el.fileTreeContainer ? el.fileTreeContainer.scrollTop : 0;
    state.siteFilesLoading = true;
    if (!state.siteFiles && el.fileTreeContainer) {
      el.fileTreeContainer.innerHTML = `<div class="loading-state"><div class="spinner" aria-hidden="true"></div><span>${esc(t('files.loading'))}</span></div>`;
    }
    try {
      const data = await api('/api/files');
      applySiteFilesData(data, preserveState, prevScroll);
    } catch (e) {
      if (!state.siteFiles && el.fileTreeContainer) {
        el.fileTreeContainer.innerHTML = `<div class="empty-state">${esc(e.message)}</div>`;
      }
      showToast(e.message, true);
    } finally {
      state.siteFilesLoading = false;
    }
  }

  function applySiteFilesData(data, preserveState = true, prevScroll = 0) {
    state.siteFiles = data;
    indexSiteFilesData(data);

    if (!preserveState || (state.selectedFilePath && !state.fileNodesByPath.has(state.selectedFilePath))) {
      state.selectedFilePath = null;
    }
    if (!preserveState || (state.selectedDirPath && !state.fileNodesByPath.has(state.selectedDirPath))) {
      state.selectedDirPath = null;
    }
    for (const p of Array.from(state.checkedFilePaths)) {
      const n = state.fileNodesByPath.get(p);
      if (!n || n.type !== 'file' || n.deletable === false) {
        state.checkedFilePaths.delete(p);
      }
    }

    const summary = data?.summary || { totalFiles: 0, unreferencedCount: 0 };
    if (el.fileSummaryLabel) {
      el.fileSummaryLabel.textContent = t('files.summaryCount', { count: summary.totalFiles });
    }
    if (el.fileUnrefCount) {
      el.fileUnrefCount.textContent = String(summary.unreferencedCount || 0);
    }

    renderFileTree();
    if (el.fileTreeContainer && preserveState) {
      el.fileTreeContainer.scrollTop = prevScroll;
    }
    renderFileReferences();
  }

  function getFolderSvg(folderKind) {
    switch (folderKind) {
      case 'conf':
        return `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7z"/>
          <circle cx="12" cy="13" r="2.3"/>
          <path d="M12 9.5v1M12 15.5v1M9.5 13h-1M15.5 13h-1"/>
        </svg>`;
      case 'contents':
        return `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7z"/>
          <path d="M8 12h8M8 15h5"/>
        </svg>`;
      case 'runtime':
        return `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7z"/>
          <polyline points="8.5 11.5 10.5 13.5 8.5 15.5"/>
          <line x1="12.5" y1="15.5" x2="15.5" y2="15.5"/>
        </svg>`;
      case 'template':
        return `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7z"/>
          <rect x="8" y="10.5" width="8" height="5.5" rx="0.8"/>
          <line x1="11.2" y1="10.5" x2="11.2" y2="16"/>
        </svg>`;
      default:
        return `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7z"/>
        </svg>`;
    }
  }

  function getFileSvg(fileType) {
    switch (fileType) {
      case 'html':
        return `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
          <polyline points="14 2 14 8 20 8"/>
          <polyline points="9.5 13 7.5 15 9.5 17"/>
          <polyline points="14.5 13 16.5 15 14.5 17"/>
        </svg>`;
      case 'css':
        return `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
          <polyline points="14 2 14 8 20 8"/>
          <path d="M10 12.5c-1 0-1.5.5-1.5 1.3s-.5 1.2-1 1.2c.5 0 1 .5 1 1.2s.5 1.3 1.5 1.3"/>
          <path d="M14 12.5c1 0 1.5.5 1.5 1.3s.5 1.2 1 1.2c-.5 0-1 .5-1 1.2s-.5 1.3-1.5 1.3"/>
        </svg>`;
      case 'image':
        return `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <rect x="3" y="4" width="18" height="16" rx="2"/>
          <circle cx="8.5" cy="9.5" r="1.5"/>
          <polyline points="21 16 15.5 10.5 7 19"/>
        </svg>`;
      case 'log':
        return `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
          <polyline points="14 2 14 8 20 8"/>
          <line x1="8" y1="12" x2="16" y2="12"/>
          <line x1="8" y1="15.5" x2="13" y2="15.5"/>
          <circle cx="15.5" cy="16.5" r="1.5"/>
        </svg>`;
      case 'js':
        return `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
          <polyline points="14 2 14 8 20 8"/>
          <path d="M10.5 12v4.2a1.3 1.3 0 0 1-2.5.4"/>
          <path d="M15.8 13a1.4 1.4 0 0 0-2.3.5c-.2.9 2.3 1 2.2 2.3a1.4 1.4 0 0 1-2.6.5"/>
        </svg>`;
      case 'json':
        return `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
          <polyline points="14 2 14 8 20 8"/>
          <circle cx="9.5" cy="15" r="1"/>
          <circle cx="14.5" cy="15" r="1"/>
        </svg>`;
      case 'data':
        return `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <ellipse cx="12" cy="6" rx="7" ry="3"/>
          <path d="M5 6v12c0 1.7 3.1 3 7 3s7-1.3 7-3V6"/>
          <path d="M5 12c0 1.7 3.1 3 7 3s7-1.3 7-3"/>
        </svg>`;
      case 'text':
        return `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
          <polyline points="14 2 14 8 20 8"/>
          <line x1="8" y1="13" x2="16" y2="13"/>
          <line x1="8" y1="17" x2="14" y2="17"/>
        </svg>`;
      default:
        return `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
          <polyline points="14 2 14 8 20 8"/>
        </svg>`;
    }
  }

  function buildVisibleFileTreeRows() {
    const tree = state.siteFiles?.tree || [];
    const query = state.fileTreeQuery.trim().toLowerCase();
    const unrefOnly = state.fileTreeUnreferencedOnly;
    const isFiltering = query !== '' || unrefOnly;
    const rows = [];

    const filterNodes = (nodes) => {
      const out = [];
      for (const n of nodes) {
        if (n.type === 'dir') {
          const filteredChildren = filterNodes(n.children || []);
          const dirMatches = !unrefOnly && query !== '' && n.path.toLowerCase().includes(query);
          if (!isFiltering || filteredChildren.length > 0 || dirMatches) {
            out.push({ ...n, children: dirMatches && filteredChildren.length === 0 ? (n.children || []) : filteredChildren });
          }
        } else {
          if (unrefOnly && !n.unreferenced) continue;
          if (query !== '' && !n.path.toLowerCase().includes(query) && !n.name.toLowerCase().includes(query)) continue;
          out.push(n);
        }
      }
      return out;
    };

    const filteredTree = isFiltering ? filterNodes(tree) : tree;

    const flatten = (nodes, level) => {
      for (const n of nodes) {
        if (n.type === 'dir') {
          const collapsed = !isFiltering && state.collapsedDirs.has(n.path);
          rows.push({
            type: 'dir',
            level,
            path: n.path,
            name: n.name,
            folderKind: n.folderKind || 'other',
            hasChildren: (n.children || []).length > 0,
            collapsed,
          });
          if (!collapsed && n.children && n.children.length > 0) {
            flatten(n.children, level + 1);
          }
        } else {
          rows.push({
            type: 'file',
            level,
            path: n.path,
            name: n.name,
            fileType: n.fileType || 'other',
            unreferenced: Boolean(n.unreferenced),
            referenceCount: Number(n.referenceCount || 0),
            deletable: n.deletable !== false,
          });
        }
      }
    };
    flatten(filteredTree, 0);
    return rows;
  }

  function updateFileSelectionButtons() {
    const count = state.checkedFilePaths.size;
    if (el.btnDeleteFiles) {
      el.btnDeleteFiles.disabled = count === 0;
      el.btnDeleteFiles.textContent = count > 0
        ? t('files.deleteSelectedCount', { count })
        : t('files.deleteSelected');
    }
    if (el.btnClearFileSelection) {
      el.btnClearFileSelection.classList.toggle('hidden', count === 0);
    }
    if (el.btnFilterUnreferenced) {
      el.btnFilterUnreferenced.classList.toggle('active', state.fileTreeUnreferencedOnly);
      el.btnFilterUnreferenced.setAttribute('aria-pressed', state.fileTreeUnreferencedOnly ? 'true' : 'false');
    }
  }

  function getExpandableFileDirPaths() {
    const dirs = [];
    const walk = (nodes) => {
      for (const n of (nodes || [])) {
        if (n.type === 'dir') {
          if ((n.children || []).length > 0) {
            dirs.push(n.path);
          }
          walk(n.children);
        }
      }
    };
    walk(state.siteFiles?.tree || []);
    return dirs;
  }

  function updateFileTreeExpandButton() {
    const btn = el.btnFileTreeExpandToggle;
    if (!btn) return;
    const dirs = getExpandableFileDirPaths();
    const isFiltering = state.fileTreeQuery.trim() !== '' || state.fileTreeUnreferencedOnly;
    const anyExpanded = dirs.some(p => !state.collapsedDirs.has(p));
    const label = anyExpanded ? t('tree.collapseAll') : t('tree.expandAll');
    btn.innerHTML = getTreeExpandToggleSvg(anyExpanded);
    btn.title = label;
    btn.setAttribute('aria-label', label);
    btn.disabled = dirs.length === 0 || isFiltering;
  }

  function toggleFileTreeExpandAll() {
    const dirs = getExpandableFileDirPaths();
    if (dirs.length === 0) return;
    const anyExpanded = dirs.some(p => !state.collapsedDirs.has(p));
    if (anyExpanded) {
      for (const p of dirs) state.collapsedDirs.add(p);
    } else {
      state.collapsedDirs.clear();
    }
    renderFileTree();
  }

  function renderFileTree() {
    if (!el.fileTreeContainer) return;
    updateFileSelectionButtons();
    updateFileTreeExpandButton();
    if (!state.siteFiles) {
      el.fileTreeContainer.innerHTML = state.siteFilesLoading
        ? `<div class="loading-state"><div class="spinner" aria-hidden="true"></div><span>${esc(t('files.loading'))}</span></div>`
        : `<div class="empty-state">${esc(t('site.loading'))}</div>`;
      return;
    }
    const rows = buildVisibleFileTreeRows();
    if (rows.length === 0) {
      const emptyMsg = state.fileTreeUnreferencedOnly ? t('files.noUnreferenced') : t('files.noMatch');
      el.fileTreeContainer.innerHTML = `<div class="empty-state">${esc(emptyMsg)}</div>`;
      return;
    }
    const html = rows.map(r => {
      const indent = 8 + r.level * 14;
      if (r.type === 'dir') {
        const isSelected = state.selectedDirPath === r.path && !state.selectedFilePath;
        const toggle = r.hasChildren
          ? `<span class="tree-toggle" data-file-dir-toggle="${esc(r.path)}">${r.collapsed ? '▶' : '▼'}</span>`
          : '<span class="tree-toggle"></span>';
        return `<div class="tree-node ${isSelected ? 'selected' : ''}" style="padding-left:${indent}px" data-file-node="dir" data-path="${esc(r.path)}">
          ${toggle}<span class="tree-svg-icon folder-${esc(r.folderKind)}" title="${esc(r.folderKind)}">${getFolderSvg(r.folderKind)}</span>
          <span class="tree-label" title="${esc(r.path)}">${esc(r.name)}</span>
        </div>`;
      }
      const isSelected = state.selectedFilePath === r.path;
      const isChecked = state.checkedFilePaths.has(r.path);
      const unrefDot = r.unreferenced
        ? `<span class="tree-unref-dot" title="${esc(t('files.unreferencedTooltip'))}">!</span>`
        : '';
      const statusBadge = r.unreferenced
        ? `<span class="tree-unref-tag" title="${esc(t('files.unreferencedTooltip'))}">${esc(t('files.unreferencedTag'))}</span>`
        : `<span class="tree-ref-count" title="${esc(t('files.refCountTooltip', { count: r.referenceCount }))}">${r.referenceCount}</span>`;
      const iconTitle = r.unreferenced
        ? `${r.fileType} (${t('files.unreferencedTooltip')})`
        : r.fileType;
      return `<div class="tree-node ${isSelected ? 'selected' : ''} ${r.unreferenced ? 'tree-node-unreferenced' : ''}" style="padding-left:${indent + 12}px" data-file-node="file" data-path="${esc(r.path)}">
        <input type="checkbox" class="tree-checkbox" data-file-check="${esc(r.path)}" ${isChecked ? 'checked' : ''} ${r.deletable ? '' : 'disabled'} title="${esc(r.deletable ? t('files.checkToDelete') : t('files.protectedFile'))}">
        <span class="tree-svg-icon file-${esc(r.fileType)} ${r.unreferenced ? 'is-unreferenced' : ''}" title="${esc(iconTitle)}">${getFileSvg(r.fileType)}${unrefDot}</span>
        <span class="tree-label" title="${esc(r.path)}">${esc(r.name)}</span>
        ${statusBadge}
      </div>`;
    }).join('');
    el.fileTreeContainer.innerHTML = html;
  }

  function renderFileReferences() {
    if (!el.fileRefsContainer) return;
    const path = state.selectedFilePath;
    if (!path || !state.fileNodesByPath.has(path)) {
      el.fileRefsTitle.textContent = t('files.refsTitle');
      el.fileRefsCount.classList.add('hidden');
      el.fileRefsActions.innerHTML = '';
      el.fileRefsContainer.innerHTML = `<div class="empty-state">${esc(t('files.refsEmpty'))}</div>`;
      return;
    }
    const node = state.fileNodesByPath.get(path);
    const refs = state.siteFiles?.references?.[path] || [];
    el.fileRefsTitle.textContent = t('files.refsTitleFor', { name: node.name });
    el.fileRefsCount.textContent = String(refs.length);
    el.fileRefsCount.className = 'badge ' + (refs.length === 0 ? 'badge-warn' : 'badge-ok');
    el.fileRefsCount.classList.remove('hidden');
    el.fileRefsActions.innerHTML = '';

    const metaHtml = `
      <div class="file-meta-bar">
        <div class="file-meta-path">${esc(node.path)}</div>
        <span class="file-meta-stat">${esc(t('files.metaType'))}: <strong>${esc(node.fileType)}</strong></span>
        <span class="file-meta-stat">${esc(t('files.metaSize'))}: <strong>${esc(formatFileSize(node.size))}</strong></span>
        <span class="file-meta-stat">${esc(t('files.metaUpdated'))}: ${esc(formatMtime(node.mtime))}</span>
      </div>
    `;

    if (refs.length === 0) {
      el.fileRefsContainer.innerHTML = `${metaHtml}<div class="empty-state">${esc(t('files.refsNone'))}</div>`;
      return;
    }

    const itemsHtml = refs.map((ref, idx) => {
      let badgeText = ref.sourceType;
      let badgeCls = 'badge-muted';
      let primaryLabel = ref.sourcePath || '';
      let subLabel = ref.raw || '';

      if (ref.sourceType === 'table_content') {
        badgeText = 'mghtable';
        badgeCls = 'badge-content';
        primaryLabel = `${ref.caption || ref.contentid || '(未設定)'} (${ref.contentid || ''})`;
        subLabel = `${ref.key}: ${ref.raw || ''}`;
      } else if (ref.sourceType === 'system') {
        badgeText = t('files.refKindSystem');
        badgeCls = 'badge-template';
        primaryLabel = t('files.refSystemEntry');
        subLabel = ref.sourcePath || '';
      } else if (ref.sourceType === 'config') {
        badgeText = 'config';
        badgeCls = 'badge-template';
        primaryLabel = ref.sourcePath || 'conf/mghsite.json';
        subLabel = `${ref.key}: ${ref.raw || ''}`;
      } else if (ref.sourceType === 'html') {
        badgeText = 'HTML';
        badgeCls = 'badge-banner';
        primaryLabel = `${ref.sourcePath}:${ref.line || 1}`;
        subLabel = `${ref.kind || ''}: ${ref.raw || ''}`;
      } else if (ref.sourceType === 'css') {
        badgeText = 'CSS';
        badgeCls = 'badge-template';
        primaryLabel = `${ref.sourcePath}:${ref.line || 1}`;
        subLabel = `${ref.kind || ''}: ${ref.raw || ''}`;
      } else if (ref.sourceType === 'js') {
        badgeText = 'JS';
        badgeCls = 'badge-banner';
        primaryLabel = `${ref.sourcePath}:${ref.line || 1}`;
        subLabel = `${ref.kind || ''}: ${ref.raw || ''}`;
      }

      return `<li class="file-ref-item">
        <div class="file-ref-main">
          <div class="file-ref-head">
            <span class="badge ${badgeCls}">${esc(badgeText)}</span>
            <a href="#" class="file-ref-link" data-file-ref-idx="${idx}" title="${esc(primaryLabel)}">${esc(primaryLabel)}</a>
          </div>
          <div class="file-ref-sub" title="${esc(subLabel)}">${esc(subLabel)}</div>
        </div>
      </li>`;
    }).join('');

    el.fileRefsContainer.innerHTML = `${metaHtml}<ul class="file-ref-list">${itemsHtml}</ul>`;
  }

  async function selectSiteFile(filePath, openRight = true) {
    const node = state.fileNodesByPath.get(filePath);
    if (!node || node.type !== 'file') return;
    state.selectedFilePath = filePath;
    const slashIdx = filePath.lastIndexOf('/');
    state.selectedDirPath = slashIdx >= 0 ? filePath.slice(0, slashIdx) : '';
    // 祖先フォルダを展開
    if (slashIdx >= 0) {
      const parts = filePath.slice(0, slashIdx).split('/');
      let cur = '';
      for (const p of parts) {
        cur = cur ? `${cur}/${p}` : p;
        state.collapsedDirs.delete(cur);
      }
    }
    renderFileTree();
    renderFileReferences();
    if (!openRight) return;

    if (node.viewMode === 'asset') {
      await openAsset(filePath);
    } else if (node.viewMode === 'asset-source') {
      await openAsset(filePath, 'source');
    } else {
      await openGenericFileView(node);
    }
  }

  async function openGenericFileView(node) {
    state.viewingFile = node;
    el.fileViewTitle.textContent = node.path;
    const wsRel = formatWorkspaceRelativePath(node.path);
    if (el.fileViewRelPath) {
      el.fileViewRelPath.textContent = wsRel;
      el.fileViewRelPath.title = wsRel;
    }
    el.fileViewBadge.textContent = (node.fileType || 'file').toUpperCase();
    el.fileViewMeta.textContent = `${formatFileSize(node.size)} / ${formatMtime(node.mtime)}`;
    el.fileViewWarn.classList.add('hidden');
    el.fileViewImageWrap.classList.add('hidden');
    el.fileViewAce?.classList.add('hidden');
    el.fileViewText.classList.add('hidden');
    el.fileViewBinary.classList.add('hidden');

    const isSiteCfg = node.path.toLowerCase() === 'conf/mghsite.json' || node.path.toLowerCase() === 'conf/mghconfig.json';
    el.btnFileOpenConfig?.classList.toggle('hidden', !isSiteCfg);

    setRightView('file');

    if (node.viewMode === 'image') {
      const rawUrl = `/api/file-raw?path=${encodeURIComponent(node.path)}&_t=${Date.now()}`;
      el.fileViewImg.onload = () => {
        el.fileViewImageMeta.textContent = `${el.fileViewImg.naturalWidth} × ${el.fileViewImg.naturalHeight} px  |  ${formatFileSize(node.size)}`;
      };
      el.fileViewImg.onerror = () => {
        el.fileViewImageMeta.textContent = t('files.imageLoadError');
      };
      el.fileViewImg.src = rawUrl;
      el.fileViewImg.alt = node.name;
      el.fileViewImageWrap.classList.remove('hidden');
      return;
    }

    if (node.viewMode === 'text-readonly') {
      try {
        const res = await api(`/api/file-content?path=${encodeURIComponent(node.path)}`);
        if (res.isBinary) {
          el.fileViewBinary.textContent = t('files.binaryNotice');
          el.fileViewBinary.classList.remove('hidden');
          return;
        }
        if (res.truncated) {
          el.fileViewWarn.textContent = t('files.truncatedWarn');
          el.fileViewWarn.classList.remove('hidden');
        }
        if (fileViewAce && el.fileViewAce) {
          fileViewAce.getSession().setMode(getAceModeForPath(node.path));
          fileViewAce.setValue(res.content || '', -1);
          el.fileViewAce.classList.remove('hidden');
          requestAnimationFrame(() => fileViewAce.resize());
        } else {
          el.fileViewText.textContent = res.content || '';
          el.fileViewText.classList.remove('hidden');
        }
      } catch (e) {
        el.fileViewBinary.textContent = e.message;
        el.fileViewBinary.classList.remove('hidden');
      }
      return;
    }

    el.fileViewBinary.textContent = t('files.binaryNotice');
    el.fileViewBinary.classList.remove('hidden');
  }

  function defaultDirForTemplateKind(kind) {
    if (state.selectedDirPath) return state.selectedDirPath;
    if (kind === 'html_template' || kind === 'css' || kind === 'js') {
      const tpl = String(state.site?.templateDir || './template/default').replace(/^\.\//, '').replace(/^\/+/, '');
      return tpl || 'template';
    }
    return 'contents';
  }

  function defaultExtForTemplateKind(kind) {
    if (kind === 'css') return '.css';
    if (kind === 'js') return '.js';
    return '.html';
  }

  function computeNewFileRelPath() {
    const kind = el.selectNewFileTemplate?.value || 'html_content';
    const dir = (el.inputNewFileDir?.value || '').trim().replace(/\\/g, '/').replace(/^\/+|\/+$/g, '');
    let name = (el.inputNewFileName?.value || '').trim().replace(/\\/g, '/').replace(/^\/+/, '');
    if (name && !/\.[A-Za-z0-9]+$/.test(name)) {
      name += defaultExtForTemplateKind(kind);
    }
    if (!name) return '';
    return dir ? `${dir}/${name}` : name;
  }

  function updateNewFilePathPreview() {
    const rel = computeNewFileRelPath();
    if (el.newFilePathPreview) {
      el.newFilePathPreview.textContent = rel || '-';
    }
  }

  function openNewFileModal() {
    if (!el.modalNewFile) return;
    el.newFileError.classList.add('hidden');
    el.newFileError.textContent = '';
    el.selectNewFileTemplate.value = 'html_content';
    el.inputNewFileDir.value = defaultDirForTemplateKind('html_content');
    el.inputNewFileName.value = '';
    el.inputNewFileTitle.value = '';
    updateNewFilePathPreview();
    el.modalNewFile.classList.remove('hidden');
    setTimeout(() => el.inputNewFileName.focus(), 0);
  }

  function closeNewFileModal() {
    el.modalNewFile?.classList.add('hidden');
  }

  async function submitNewFile(ev) {
    ev.preventDefault();
    const templateKind = el.selectNewFileTemplate.value;
    const relPath = computeNewFileRelPath();
    const title = el.inputNewFileTitle.value.trim();
    if (!relPath) {
      el.newFileError.textContent = t('files.enterFileName');
      el.newFileError.classList.remove('hidden');
      return;
    }
    el.newFileError.classList.add('hidden');
    el.btnSubmitNewFile.disabled = true;
    try {
      const res = await api('/api/files', {
        method: 'POST',
        body: JSON.stringify({ path: relPath, templateKind, title }),
      });
      closeNewFileModal();
      applySiteFilesData(res.files, true);
      if (res.check) renderDiag(res.check);
      loadAssetsList();
      await selectSiteFile(res.created, true);
      showToast(t('toast.fileCreated', { path: res.created }));
    } catch (e) {
      el.newFileError.textContent = e.message;
      el.newFileError.classList.remove('hidden');
    } finally {
      el.btnSubmitNewFile.disabled = false;
    }
  }

  let pendingDeleteFilePaths = [];

  function openDeleteFilesModal(explicitPaths = null) {
    const paths = Array.isArray(explicitPaths)
      ? explicitPaths.filter(p => state.fileNodesByPath.get(p)?.deletable !== false)
      : Array.from(state.checkedFilePaths).filter(p => state.fileNodesByPath.get(p)?.deletable !== false);
    if (paths.length === 0) return;

    pendingDeleteFilePaths = paths;
    el.deleteFilesError.classList.add('hidden');
    el.deleteFilesError.textContent = '';
    el.deleteFilesMessage.textContent = t('modal.deleteFilesLead', { count: paths.length });

    let referencedCount = 0;
    el.deleteFilesList.innerHTML = paths.map(p => {
      const node = state.fileNodesByPath.get(p);
      const refCount = Number(node?.referenceCount || 0);
      if (refCount > 0) ++referencedCount;
      const badge = refCount > 0
        ? `<span class="badge badge-warn">${esc(t('files.referencedCountBadge', { count: refCount }))}</span>`
        : `<span class="badge badge-muted">${esc(t('files.unreferencedTag'))}</span>`;
      return `<li><span>${esc(p)}</span>${badge}</li>`;
    }).join('');

    if (referencedCount > 0) {
      el.deleteFilesRefWarn.textContent = t('modal.deleteFilesRefWarn', { count: referencedCount });
      el.deleteFilesRefWarn.classList.remove('hidden');
    } else {
      el.deleteFilesRefWarn.classList.add('hidden');
    }

    el.modalDeleteFiles.classList.remove('hidden');
    setTimeout(() => el.btnCancelDeleteFiles.focus(), 0);
  }

  function closeDeleteFilesModal() {
    pendingDeleteFilePaths = [];
    el.modalDeleteFiles?.classList.add('hidden');
  }

  async function confirmDeleteFiles() {
    if (pendingDeleteFilePaths.length === 0) return;
    el.deleteFilesError.classList.add('hidden');
    el.btnConfirmDeleteFiles.disabled = true;
    try {
      const targetPaths = [...pendingDeleteFilePaths];
      const res = await api('/api/files', {
        method: 'DELETE',
        body: JSON.stringify({ paths: targetPaths, confirm: true }),
      });
      closeDeleteFilesModal();
      const deletedSet = new Set(res.deleted || []);
      for (const p of deletedSet) {
        state.checkedFilePaths.delete(p);
      }
      applySiteFilesData(res.files, true);
      if (res.check) renderDiag(res.check);
      loadSite(true);
      loadAssetsList();
      if ((state.rightView === 'asset' && state.asset && deletedSet.has(state.asset.path))
        || (state.rightView === 'file' && state.viewingFile && deletedSet.has(state.viewingFile.path))) {
        state.asset = null;
        state.assetDirty = false;
        state.viewingFile = null;
        setRightView('page');
        refreshPagePreview();
      }
      showToast(t('toast.filesDeleted', { count: deletedSet.size }));
    } catch (e) {
      el.deleteFilesError.textContent = e.message;
      el.deleteFilesError.classList.remove('hidden');
    } finally {
      el.btnConfirmDeleteFiles.disabled = false;
    }
  }

  // ---- Separated Config View / Edit (2 scopes: site / studio) ----
  function getNestedConfigVal(raw, dotKey) {
    if (!raw || typeof raw !== 'object') return undefined;
    if (!dotKey.includes('.')) return raw[dotKey];
    let cur = raw;
    for (const seg of dotKey.split('.')) {
      if (cur == null || typeof cur !== 'object' || !(seg in cur)) return undefined;
      cur = cur[seg];
    }
    return cur;
  }

  async function openConfigView(scope = null) {
    const targetScope = scope || state.configScope || 'site';
    try {
      const data = await api(`/api/config?scope=${encodeURIComponent(targetScope)}`);
      state.configData = data;
      state.configScope = data.scope || targetScope;
      state.configDirty = false;
      el.configDirty.classList.add('hidden');
      el.configErrors.classList.add('hidden');
      renderConfigScopeTabs();
      renderConfigForm(data);
      setRightView('config');
    } catch (e) {
      showToast(e.message, true);
    }
  }

  function renderConfigScopeTabs() {
    el.configScopeTabs.querySelectorAll('.scope-tab').forEach(btn => {
      btn.classList.toggle('active', btn.dataset.scope === state.configScope);
    });
  }

  function configScopeLabel(scope, fallback = '') {
    if (scope === 'site') return t('config.scopeSite');
    if (scope === 'studio') return t('config.scopeStudio');
    return fallback || t('config.title');
  }

  function configScopeDesc(scope, fallback = '') {
    if (scope === 'site') return t('config.scopeSiteDesc');
    if (scope === 'studio') return t('config.scopeStudioDesc');
    return fallback || '';
  }

  function translateConfigText(i18nKey, fallback) {
    const translated = t(i18nKey);
    return translated === i18nKey ? (fallback || '') : translated;
  }

  function renderConfigForm(data) {
    const scopeInfo = data.scopes?.[state.configScope] || data;
    el.configTitle.textContent = configScopeLabel(state.configScope, scopeInfo.label);
    el.configPathLabel.textContent = scopeInfo.configPath || data.configPath || '';
    el.configScopeDesc.textContent = configScopeDesc(state.configScope, scopeInfo.desc);

    const categoriesByScope = {
      site: [
        { id: 'site', title: t('config.cat.site') },
        { id: 'responsive', title: t('config.cat.responsive') },
        { id: 'pathConvert', title: t('config.cat.pathConvert') },
        { id: 'replaceWord', title: t('config.cat.replaceWord') },
        { id: 'counter', title: t('config.cat.counter') },
        { id: 'banner', title: t('config.cat.banner') },
        { id: 'accessReport', title: t('config.cat.accessReport') },
      ],
      studio: [
        { id: 'server', title: t('config.cat.server') },
        { id: 'watch', title: t('config.cat.watch') },
        { id: 'workspace', title: t('config.cat.workspace') },
        { id: 'log', title: t('config.cat.log') },
        { id: 'lock', title: t('config.cat.lock') },
      ],
    };
    const categories = categoriesByScope[state.configScope] || [{ id: 'default', title: t('config.cat.default') }];
    const schema = scopeInfo.schema || data.schema || {};
    const raw = scopeInfo.raw || data.raw || {};
    const checks = scopeInfo.pathChecks || data.pathChecks || {};

    const html = categories.map(cat => {
      const rows = Object.entries(schema)
        .filter(([, meta]) => meta.category === cat.id)
        .map(([key, meta]) => {
          const val = getNestedConfigVal(raw, key);
          let control = '';
          if (meta.type === 'boolean') {
            control = `<label class="checkbox-inline"><input type="checkbox" data-cfg-key="${esc(key)}" data-cfg-type="boolean" ${val ? 'checked' : ''}> ${esc(t('config.enabledTrue'))}</label>`;
          } else if (meta.type === 'integer' || meta.type === 'number') {
            const step = meta.type === 'number' ? 'any' : '1';
            control = `<input class="input" type="number" step="${step}" data-cfg-key="${esc(key)}" data-cfg-type="${meta.type}" value="${esc(val ?? '')}">`;
          } else if (meta.type === 'object') {
            const entries = (val && typeof val === 'object') ? Object.entries(val) : [];
            control = `<div id="replace-word-list" data-cfg-key="${esc(key)}" data-cfg-type="object">
              ${entries.map(([k, v]) => renderReplaceWordRow(k, v)).join('')}
            </div>
            <button type="button" class="btn btn-xs" id="btn-add-replace-word" style="margin-top:4px">${esc(t('config.addReplaceWord'))}</button>`;
          } else if (meta.type === 'string_list') {
            const joined = Array.isArray(val) ? val.join(', ') : (val ?? '');
            control = `<input class="input" type="text" data-cfg-key="${esc(key)}" data-cfg-type="string_list" value="${esc(joined)}">`;
          } else {
            control = `<input class="input" type="text" data-cfg-key="${esc(key)}" data-cfg-type="string" value="${esc(val ?? '')}">`;
          }

          let pathInfo = '';
          if (checks[key]) {
            const pc = checks[key];
            if (pc.resolved) {
              const cls = pc.exists ? 'path-ok' : 'path-ng';
              const mark = pc.exists ? t('config.pathExists') : t('config.pathMissing');
              pathInfo = `<div class="path-preview"><span class="${cls}">${esc(mark)}</span><span>${esc(t('config.pathResolved'))} ${esc(pc.resolved)}</span></div>`;
            }
          }

          const reqBadge = meta.required ? ` <span class="badge badge-muted">${esc(t('config.required'))}</span>` : '';
          const fieldLabel = translateConfigText(`config.field.${key}.label`, meta.label);
          const fieldDesc = translateConfigText(`config.field.${key}.desc`, meta.desc);
          return `<div class="config-row">
            <div>
              <div class="config-key">${esc(key)}${reqBadge}</div>
              <div class="config-label">${esc(fieldLabel)}</div>
            </div>
            <div>${control}${pathInfo}</div>
            <div class="config-desc">${esc(fieldDesc)}</div>
          </div>`;
        }).join('');

      return `<section class="config-card"><div class="config-card-header">${esc(cat.title)}</div>${rows}</section>`;
    }).join('');

    el.configContainer.innerHTML = html;
    el.configContainer.oninput = () => {
      state.configDirty = true;
      el.configDirty.classList.remove('hidden');
    };

    document.getElementById('btn-add-replace-word')?.addEventListener('click', () => {
      document.getElementById('replace-word-list')?.insertAdjacentHTML('beforeend', renderReplaceWordRow('', ''));
      state.configDirty = true;
      el.configDirty.classList.remove('hidden');
    });
  }

  function renderReplaceWordRow(pattern, replacement) {
    return `<div class="kv-editor-row">
      <input class="input input-sm" data-rw-k value="${esc(pattern)}" placeholder="${esc(t('config.replacePatternPlaceholder'))}">
      <input class="input input-sm" data-rw-v value="${esc(replacement)}" placeholder="${esc(t('config.replaceValuePlaceholder'))}">
      <button type="button" class="btn btn-xs" onclick="this.parentElement.remove()">×</button>
    </div>`;
  }

  async function saveConfig() {
    if (!state.configData) return;
    el.configErrors.classList.add('hidden');
    const payload = {};
    el.configContainer.querySelectorAll('[data-cfg-key]').forEach(input => {
      const key = input.dataset.cfgKey;
      const type = input.dataset.cfgType;
      if (type === 'boolean') {
        payload[key] = Boolean(input.checked);
      } else if (type === 'integer') {
        if (input.value !== '') payload[key] = Number.parseInt(input.value, 10);
      } else if (type === 'number') {
        if (input.value !== '') payload[key] = Number.parseFloat(input.value);
      } else if (type === 'object') {
        const obj = {};
        input.querySelectorAll('.kv-editor-row').forEach(row => {
          const k = row.querySelector('[data-rw-k]')?.value ?? '';
          const v = row.querySelector('[data-rw-v]')?.value ?? '';
          if (k !== '') obj[k] = v;
        });
        payload[key] = obj;
      } else if (type === 'string_list') {
        payload[key] = input.value.split(',').map(s => s.trim()).filter(Boolean);
      } else {
        payload[key] = input.value;
      }
    });

    try {
      const res = await api(`/api/config?scope=${encodeURIComponent(state.configScope)}`, {
        method: 'PUT',
        body: JSON.stringify({ scope: state.configScope, values: payload }),
      });
      state.configData = res.config;
      state.configDirty = false;
      el.configDirty.classList.add('hidden');
      renderConfigForm(res.config);
      renderDiag(res.check);
      loadSite(true);
      showToast(t('toast.configSaved', { label: configScopeLabel(state.configScope, state.configData.scopes?.[state.configScope]?.label) }));
    } catch (e) {
      el.configErrors.textContent = e.message;
      el.configErrors.classList.remove('hidden');
      showToast(t('toast.configSaveFailed'), true);
    }
  }

  // ---- Release Config Set Management & Package Build ----
  function pickDefaultStaticSiteDir() {
    const sites = state.releaseAvailableSites || [];
    if (!sites.length) return '';
    if (state.site?.siteName) {
      const matched = sites.find(s => s.name === state.site.siteName);
      if (matched) return matched.siteDir;
    }
    return sites[0].siteDir;
  }

  function defaultReleaseDraft(name = 'prod', type = 'dynamic') {
    const sites = (state.releaseAvailableSites || []).map(s => ({
      siteDir: s.siteDir,
      enabled: true,
    }));
    const defaultStaticSiteDir = pickDefaultStaticSiteDir();
    return {
      configVer: '2.1.0',
      release: {
        name,
        type: type === 'static' ? 'static' : 'dynamic',
        description: '',
        outputDir: `../../../dist/${name}`,
        httpsRedirect: true,
      },
      server: {
        origin: 'https://example.sakura.ne.jp',
        dataDir: '../data',
        upperLevelAccess: false,
      },
      sites,
      log: {
        file: '../logs/mghserver.log',
        maxSize: 1024000,
      },
      lock: {
        dir: '${dataDir}/locks',
        retryCount: 50,
        waitTime: 0.2,
        timeOut: 10,
      },
      static: {
        pack: true,
        clear: false,
        sites: defaultStaticSiteDir
          ? [{ siteDir: defaultStaticSiteDir, mode: 'all', groupId: '', targetId: '' }]
          : [],
      },
    };
  }

  function normalizeStaticSitesList(staticSec) {
    if (!staticSec || typeof staticSec !== 'object') return [];
    if (Array.isArray(staticSec.sites)) {
      return staticSec.sites
        .filter(s => s && typeof s === 'object' && s.siteDir)
        .map(s => ({
          siteDir: String(s.siteDir),
          mode: ['all', 'group', 'target'].includes(s.mode) ? s.mode : 'all',
          groupId: String(s.groupId ?? ''),
          targetId: String(s.targetId ?? ''),
        }));
    }
    if (typeof staticSec.siteDir === 'string' && staticSec.siteDir.trim() !== '') {
      return [{
        siteDir: staticSec.siteDir.trim(),
        mode: ['all', 'group', 'target'].includes(staticSec.mode) ? staticSec.mode : 'all',
        groupId: String(staticSec.groupId ?? ''),
        targetId: String(staticSec.targetId ?? ''),
      }];
    }
    return [];
  }

  function formatStaticModeMeta(item) {
    const names = Array.isArray(item.staticSiteNames) ? item.staticSiteNames : [];
    if (names.length > 1) {
      return `${names.length} サイト (${names.join(', ')})`;
    }
    const siteLabel = names[0] || item.staticSiteName || '(サイト未選択)';
    const mode = item.staticMode || 'all';
    if (mode === 'group') return `${siteLabel} / グループ: ${item.staticGroupId || '(未選択)'}`;
    if (mode === 'target') return `${siteLabel} / 対象: ${item.staticTargetId || '(未選択)'}`;
    return `${siteLabel} / 全ページ (-a)`;
  }

  function buildStaticSelectOptions(items, selectedValue, emptyLabel) {
    if (!items || !items.length) {
      const fallback = selectedValue
        ? `<option value="${esc(selectedValue)}" selected>${esc(selectedValue)}</option>`
        : `<option value="">${esc(emptyLabel)}</option>`;
      return fallback;
    }
    let hasSelected = false;
    const opts = items.map(it => {
      const val = it.id;
      const label = it.label ?? (it.title ? `${it.id} (${it.title})` : it.id);
      const sel = val === selectedValue ? 'selected' : '';
      if (sel) hasSelected = true;
      return `<option value="${esc(val)}" ${sel}>${esc(label)}</option>`;
    });
    if (selectedValue && !hasSelected) {
      opts.unshift(`<option value="${esc(selectedValue)}" selected>${esc(selectedValue)} (未検出)</option>`);
    }
    return opts.join('');
  }

  function syncReleaseBuildButtonLabel(type) {
    if (!el.btnReleaseBuild) return;
    el.btnReleaseBuild.textContent = type === 'static' ? '静的ページ出力' : 'リリースパッケージ作成';
  }

  async function openReleaseView(selectName = null) {
    try {
      const data = await api('/api/releases');
      state.releaseList = Array.isArray(data.releases) ? data.releases : [];
      state.releaseAvailableSites = Array.isArray(data.availableSites) ? data.availableSites : [];
      el.releaseErrors.classList.add('hidden');
      el.releaseBuildResult.classList.add('hidden');

      let chosen = null;
      if (selectName) {
        chosen = state.releaseList.find(r => r.name === selectName || r.fileName === selectName) || null;
      } else if (state.releaseSelectedName) {
        chosen = state.releaseList.find(r => r.name === state.releaseSelectedName || r.fileName === state.releaseSelectedName) || null;
      }
      if (!chosen && state.releaseList.length > 0) {
        chosen = state.releaseList[0];
      }

      if (chosen && chosen.config) {
        state.releaseSelectedName = chosen.fileName || chosen.name;
        state.releaseIsNew = false;
        renderReleaseForm(chosen.config, chosen.path || '');
      } else {
        state.releaseSelectedName = null;
        state.releaseIsNew = true;
        renderReleaseForm(defaultReleaseDraft('sakura-prod'), '(新規作成)');
      }
      state.releaseDirty = false;
      el.releaseDirty.classList.add('hidden');
      renderReleaseList();
      setRightView('release');
    } catch (e) {
      showToast(e.message, true);
    }
  }

  function renderReleaseList() {
    if (!state.releaseList.length) {
      el.releaseList.innerHTML = `<div class="empty-state" style="padding:12px">コンフィグセットはまだありません。</div>`;
      return;
    }
    el.releaseList.innerHTML = state.releaseList.map(item => {
      const key = item.fileName || item.name;
      const active = !state.releaseIsNew && key === state.releaseSelectedName ? 'active' : '';
      const isStatic = (item.type || item.config?.release?.type) === 'static';
      const typeBadge = isStatic
        ? '<span class="badge badge-type-static">静的</span>'
        : '<span class="badge badge-type-dynamic">動的</span>';
      const meta1 = isStatic
        ? formatStaticModeMeta(item)
        : (item.origin || '(origin 未設定)');
      const meta2 = item.description || (isStatic ? (item.outputDir || '') : `${item.siteCount} サイト`);
      return `<button type="button" class="release-item ${active}" data-release-name="${esc(key)}">
        <div class="release-item-head">
          <div class="release-item-name">${esc(item.name)}</div>
          ${typeBadge}
        </div>
        <div class="release-item-meta">${esc(meta1)}</div>
        <div class="release-item-meta">${esc(meta2)}</div>
      </button>`;
    }).join('');
  }

  function renderReleaseForm(cfg, pathLabel) {
    const draftBase = defaultReleaseDraft(cfg?.release?.name || 'prod');
    const rel = { ...draftBase.release, ...(cfg?.release || {}) };
    const releaseType = rel.type === 'static' ? 'static' : 'dynamic';
    rel.type = releaseType;
    const srv = { ...draftBase.server, ...(cfg?.server || {}) };
    const log = { ...draftBase.log, ...(cfg?.log || {}) };
    const lock = { ...draftBase.lock, ...(cfg?.lock || {}) };
    const staticSitesNormalized = cfg?.static ? normalizeStaticSitesList(cfg.static) : draftBase.static.sites;
    const st = {
      pack: cfg?.static && 'pack' in cfg.static ? Boolean(cfg.static.pack) : draftBase.static.pack,
      clear: cfg?.static && 'clear' in cfg.static ? Boolean(cfg.static.clear) : draftBase.static.clear,
      sites: staticSitesNormalized,
    };
    const sitesList = Array.isArray(cfg?.sites) ? cfg.sites : draftBase.sites;

    state.releaseDraftCache = {
      configVer: '2.1.0',
      release: rel,
      server: srv,
      sites: sitesList,
      log,
      lock,
      static: st,
    };

    el.releasePathLabel.textContent = pathLabel || '';
    el.btnReleaseDup.disabled = state.releaseIsNew;
    el.btnReleaseDelete.disabled = state.releaseIsNew;
    syncReleaseBuildButtonLabel(releaseType);

    let modeSpecificHtml = '';
    if (releaseType === 'static') {
      const staticSiteMap = new Map();
      for (const s of st.sites) {
        if (s && s.siteDir) staticSiteMap.set(s.siteDir, s);
      }
      const staticRows = (state.releaseAvailableSites || []).map(site => {
        const existing = staticSiteMap.get(site.siteDir);
        const included = Boolean(existing);
        const mode = existing?.mode || 'all';
        const groupOptionsHtml = buildStaticSelectOptions(
          site.groups || [],
          existing?.groupId || '',
          '(グループなし)'
        );
        const targetOptionsHtml = buildStaticSelectOptions(
          site.targets || [],
          existing?.targetId || '',
          '(ページなし)'
        );
        return `<div class="release-static-site-row ${included ? '' : 'is-unchecked'}" data-rel-static-site-dir="${esc(site.siteDir)}">
          <label class="checkbox-inline">
            <input type="checkbox" data-rel-static-include ${included ? 'checked' : ''}>
            <span><strong>${esc(site.name)}</strong> <span class="sub-label">${esc(site.title || '')} (→ ${esc(site.name)}/)</span></span>
          </label>
          <select class="select input-sm" data-rel-static-mode ${included ? '' : 'disabled'}>
            <option value="all" ${mode === 'all' ? 'selected' : ''}>全ページ (-a)</option>
            <option value="group" ${mode === 'group' ? 'selected' : ''}>グループ指定 (-g)</option>
            <option value="target" ${mode === 'target' ? 'selected' : ''}>単一ページ / コンテンツ</option>
          </select>
          <div class="release-static-target-cell">
            <select class="select input-sm ${mode === 'group' ? '' : 'hidden'}" data-rel-static-group ${included ? '' : 'disabled'}>${groupOptionsHtml}</select>
            <select class="select input-sm ${mode === 'target' ? '' : 'hidden'}" data-rel-static-target ${included ? '' : 'disabled'}>${targetOptionsHtml}</select>
          </div>
        </div>`;
      }).join('');

      modeSpecificHtml = `
        <section class="config-card">
          <div class="config-card-header">3. 出力対象サイト (static.sites)</div>
          ${staticRows || '<div class="empty-state" style="padding:12px">利用可能なサイトが見つかりません。</div>'}
        </section>

        <section class="config-card">
          <div class="config-card-header">4. 静的出力オプション (mghtool merge)</div>
          <div class="config-row">
            <div><div class="config-key">static.pack (<code>-p</code>)</div><div class="config-desc">参照している画像・CSS 等の素材を出力先へコピーしてパス解決する</div></div>
            <div><label class="checkbox-inline"><input type="checkbox" id="rel-static-pack" ${st.pack !== false ? 'checked' : ''}> 素材をまとめる (true)</label></div>
          </div>
          <div class="config-row">
            <div><div class="config-key">static.clear (<code>-c</code>)</div><div class="config-desc">出力前に各サイト出力先直下（および <code>-p</code> 時は <code>image/</code> 直下）の既存ファイルを削除する</div></div>
            <div><label class="checkbox-inline"><input type="checkbox" id="rel-static-clear" ${st.clear ? 'checked' : ''}> 事前にクリアする (true)</label></div>
          </div>
        </section>
      `;
    } else {
      const selectedMap = new Map();
      let defaultSiteDir = '';
      for (const s of sitesList) {
        if (s && s.siteDir && s.enabled !== false) {
          selectedMap.set(s.siteDir, s);
          if (s.default === true && defaultSiteDir === '') {
            defaultSiteDir = s.siteDir;
          }
        }
      }
      const availableDirs = new Set((state.releaseAvailableSites || []).map(site => site.siteDir));
      if (defaultSiteDir !== '' && !availableDirs.has(defaultSiteDir)) {
        defaultSiteDir = '';
      }

      const siteRows = (state.releaseAvailableSites || []).map(site => {
        const existing = selectedMap.get(site.siteDir);
        const checked = existing ? 'checked' : '';
        const isDefault = Boolean(existing) && defaultSiteDir === site.siteDir;
        const hasOverride = existing && ('endpoint' in existing) && existing.endpoint !== null;
        const epVal = hasOverride ? existing.endpoint : '';
        return `<div class="release-site-row" data-rel-site-dir="${esc(site.siteDir)}">
          <label class="checkbox-inline">
            <input type="checkbox" data-rel-site-include ${checked}>
            <span><strong>${esc(site.name)}</strong> <span class="sub-label">${esc(site.title || '')} (既定: ${esc(site.endpoint || '/')})</span></span>
          </label>
          <label class="checkbox-inline" title="server.origin ルート (/) アクセス時のリダイレクト先">
            <input type="radio" name="rel-default-site" value="${esc(site.siteDir)}" data-rel-site-default ${isDefault ? 'checked' : ''} ${existing ? '' : 'disabled'}>
            <span>既定サイト</span>
          </label>
          <input class="input input-sm" type="text" data-rel-site-endpoint value="${esc(epVal)}" placeholder="上書き endpoint (任意)" data-has-override="${hasOverride ? '1' : '0'}">
        </div>`;
      }).join('');

      modeSpecificHtml = `
        <section class="config-card">
          <div class="config-card-header">3. 公開サーバー設定 (server)</div>
          <div class="config-row">
            <div><div class="config-key">server.origin <span class="badge badge-muted">必須</span></div><div class="config-desc">公開先ドメインのオリジン（例: https://example.sakura.ne.jp）</div></div>
            <div><input class="input" type="text" id="rel-origin" value="${esc(srv.origin ?? '')}"></div>
          </div>
          <div class="config-row">
            <div><div class="config-key">server.dataDir</div><div class="config-desc">公開先での永続データルート（通常 ../data）</div></div>
            <div><input class="input" type="text" id="rel-dataDir" value="${esc(srv.dataDir ?? '../data')}"></div>
          </div>
          <div class="config-row">
            <div><div class="config-key">server.upperLevelAccess</div><div class="config-desc">docRoot 外の参照許可（通常 false）</div></div>
            <div><label class="checkbox-inline"><input type="checkbox" id="rel-upperLevelAccess" ${srv.upperLevelAccess ? 'checked' : ''}> 有効 (true)</label></div>
          </div>
        </section>

        <section class="config-card">
          <div class="config-card-header">4. 公開対象サイト (sites)</div>
          <div class="release-default-none-row">
            <label class="checkbox-inline">
              <input type="radio" name="rel-default-site" value="" ${defaultSiteDir === '' ? 'checked' : ''}>
              <span>既定サイトなし <span class="sub-label">（server.origin のルート / アクセス時はリダイレクトせず 404）</span></span>
            </label>
          </div>
          ${siteRows || '<div class="empty-state" style="padding:12px">利用可能なサイトが見つかりません。</div>'}
        </section>

        <section class="config-card">
          <div class="config-card-header">5. 公開用ログ・排他ロック (log / lock)</div>
          <div class="config-row">
            <div><div class="config-key">log.file</div><div class="config-desc">診断ログ出力先（例: ../logs/mghserver.log）</div></div>
            <div><input class="input" type="text" id="rel-logFile" value="${esc(log.file ?? '../logs/mghserver.log')}"></div>
          </div>
          <div class="config-row">
            <div><div class="config-key">log.maxSize</div><div class="config-desc">ログローテーションサイズ (bytes)</div></div>
            <div><input class="input" type="number" id="rel-logMaxSize" value="${esc(log.maxSize ?? 1024000)}"></div>
          </div>
          <div class="config-row">
            <div><div class="config-key">lock.dir</div><div class="config-desc">排他ロックディレクトリ（例: \${dataDir}/locks）</div></div>
            <div><input class="input" type="text" id="rel-lockDir" value="${esc(lock.dir ?? '${dataDir}/locks')}"></div>
          </div>
          <div class="config-row">
            <div><div class="config-key">lock.retryCount / waitTime / timeOut</div><div class="config-desc">再試行回数 / 待機秒 / タイムアウト秒</div></div>
            <div style="display:flex;gap:8px">
              <input class="input" type="number" id="rel-lockRetry" value="${esc(lock.retryCount ?? 50)}" title="retryCount">
              <input class="input" type="number" step="any" id="rel-lockWait" value="${esc(lock.waitTime ?? 0.2)}" title="waitTime">
              <input class="input" type="number" step="any" id="rel-lockTimeout" value="${esc(lock.timeOut ?? 10)}" title="timeOut">
            </div>
          </div>
        </section>
      `;
    }

    el.releaseFormContainer.innerHTML = `
      <section class="config-card">
        <div class="config-card-header">1. リリースタイプ (release.type)</div>
        <div class="config-row">
          <div><div class="config-key">release.type <span class="badge badge-muted">必須</span></div><div class="config-desc">出力する公開形式（動的 PHP サーバー用パッケージ / 静的 HTML 出力）</div></div>
          <div class="release-radio-group">
            <label class="checkbox-inline"><input type="radio" name="rel-type" value="dynamic" ${releaseType === 'dynamic' ? 'checked' : ''}> 動的ページ (PHP サーバー用)</label>
            <label class="checkbox-inline"><input type="radio" name="rel-type" value="static" ${releaseType === 'static' ? 'checked' : ''}> 静的ページ (HTML 出力)</label>
          </div>
        </div>
      </section>

      <section class="config-card">
        <div class="config-card-header">2. リリース基本情報 (release)</div>
        <div class="config-row">
          <div><div class="config-key">release.name <span class="badge badge-muted">必須</span></div><div class="config-desc">コンフィグセット名（英数字・ハイフン・アンダースコア・ドット）</div></div>
          <div><input class="input" type="text" id="rel-name" value="${esc(rel.name ?? '')}"></div>
        </div>
        <div class="config-row">
          <div><div class="config-key">release.description</div><div class="config-desc">公開先の説明メモ</div></div>
          <div><input class="input" type="text" id="rel-description" value="${esc(rel.description ?? '')}"></div>
        </div>
        <div class="config-row">
          <div><div class="config-key">release.outputDir</div><div class="config-desc">${releaseType === 'static' ? '出力先フォルダ（releases/ 基準の相対パスまたは絶対パス。各サイトは &lt;outputDir&gt;/&lt;サイト名&gt;/ に出力）' : 'パッケージ出力先フォルダ（releases/ 基準の相対パスまたは絶対パス）'}</div></div>
          <div><input class="input" type="text" id="rel-outputDir" value="${esc(rel.outputDir ?? '')}"></div>
        </div>
        ${releaseType === 'dynamic' ? `
        <div class="config-row">
          <div><div class="config-key">release.httpsRedirect</div><div class="config-desc">.htaccess に HTTP → HTTPS 転送ルールを含める</div></div>
          <div><label class="checkbox-inline"><input type="checkbox" id="rel-httpsRedirect" ${rel.httpsRedirect ? 'checked' : ''}> 有効 (true)</label></div>
        </div>
        ` : ''}
      </section>
      ${modeSpecificHtml}
    `;

    const syncDefaultRadios = (target) => {
      if (target?.matches('[data-rel-site-include]')) {
        const row = target.closest('.release-site-row');
        const radio = row?.querySelector('[data-rel-site-default]');
        if (radio) {
          radio.disabled = !target.checked;
          if (!target.checked && radio.checked) {
            radio.checked = false;
            const noneRadio = el.releaseFormContainer.querySelector('input[name="rel-default-site"][value=""]');
            if (noneRadio) noneRadio.checked = true;
          }
        }
      }
    };

    const syncStaticRowState = (row) => {
      if (!row) return;
      const checked = Boolean(row.querySelector('[data-rel-static-include]')?.checked);
      const modeSelect = row.querySelector('[data-rel-static-mode]');
      const groupSelect = row.querySelector('[data-rel-static-group]');
      const targetSelect = row.querySelector('[data-rel-static-target]');
      const mode = modeSelect?.value || 'all';
      row.classList.toggle('is-unchecked', !checked);
      if (modeSelect) modeSelect.disabled = !checked;
      if (groupSelect) {
        groupSelect.disabled = !checked;
        groupSelect.classList.toggle('hidden', mode !== 'group');
      }
      if (targetSelect) {
        targetSelect.disabled = !checked;
        targetSelect.classList.toggle('hidden', mode !== 'target');
      }
    };

    el.releaseFormContainer.oninput = (ev) => {
      if (ev.target?.matches('[data-rel-site-endpoint]')) {
        ev.target.dataset.hasOverride = ev.target.value !== '' ? '1' : '0';
      }
      syncDefaultRadios(ev.target);
      state.releaseDirty = true;
      el.releaseDirty.classList.remove('hidden');
    };
    el.releaseFormContainer.onchange = (ev) => {
      if (ev.target?.matches('input[name="rel-type"]')) {
        const nextType = ev.target.value === 'static' ? 'static' : 'dynamic';
        const merged = mergeReleaseFormIntoCache(releaseType);
        merged.release.type = nextType;
        state.releaseDirty = true;
        el.releaseDirty.classList.remove('hidden');
        renderReleaseForm(merged, pathLabel);
        return;
      }
      if (ev.target?.matches('[data-rel-static-include], [data-rel-static-mode]')) {
        syncStaticRowState(ev.target.closest('.release-static-site-row'));
      }
      syncDefaultRadios(ev.target);
      state.releaseDirty = true;
      el.releaseDirty.classList.remove('hidden');
    };
  }

  function mergeReleaseFormIntoCache(currentType) {
    const cache = state.releaseDraftCache ? JSON.parse(JSON.stringify(state.releaseDraftCache)) : defaultReleaseDraft();
    cache.release = {
      ...cache.release,
      name: document.getElementById('rel-name')?.value.trim() ?? (cache.release?.name || ''),
      description: document.getElementById('rel-description')?.value.trim() ?? (cache.release?.description || ''),
      outputDir: document.getElementById('rel-outputDir')?.value.trim() ?? (cache.release?.outputDir || ''),
    };
    if (currentType === 'static') {
      const staticSites = [];
      el.releaseFormContainer.querySelectorAll('.release-static-site-row').forEach(row => {
        const include = Boolean(row.querySelector('[data-rel-static-include]')?.checked);
        if (!include) return;
        const mode = row.querySelector('[data-rel-static-mode]')?.value || 'all';
        staticSites.push({
          siteDir: row.dataset.relStaticSiteDir,
          mode,
          groupId: mode === 'group' ? (row.querySelector('[data-rel-static-group]')?.value ?? '') : '',
          targetId: mode === 'target' ? (row.querySelector('[data-rel-static-target]')?.value ?? '') : '',
        });
      });
      cache.static = {
        pack: Boolean(document.getElementById('rel-static-pack')?.checked),
        clear: Boolean(document.getElementById('rel-static-clear')?.checked),
        sites: staticSites,
      };
    } else {
      cache.release.httpsRedirect = Boolean(document.getElementById('rel-httpsRedirect')?.checked);
      const sites = [];
      const defaultRadio = el.releaseFormContainer.querySelector('input[name="rel-default-site"]:checked');
      const defaultSiteDir = defaultRadio ? defaultRadio.value : '';
      el.releaseFormContainer.querySelectorAll('.release-site-row').forEach(row => {
        const include = row.querySelector('[data-rel-site-include]')?.checked;
        if (!include) return;
        const entry = {
          siteDir: row.dataset.relSiteDir,
          enabled: true,
        };
        if (defaultSiteDir !== '' && row.dataset.relSiteDir === defaultSiteDir) {
          entry.default = true;
        }
        const epInput = row.querySelector('[data-rel-site-endpoint]');
        if (epInput && (epInput.value.trim() !== '' || epInput.dataset.hasOverride === '1')) {
          entry.endpoint = epInput.value.trim();
        }
        sites.push(entry);
      });
      cache.server = {
        origin: document.getElementById('rel-origin')?.value.trim() ?? '',
        dataDir: document.getElementById('rel-dataDir')?.value.trim() ?? '../data',
        upperLevelAccess: Boolean(document.getElementById('rel-upperLevelAccess')?.checked),
      };
      cache.sites = sites;
      cache.log = {
        file: document.getElementById('rel-logFile')?.value.trim() ?? '../logs/mghserver.log',
        maxSize: Number.parseInt(document.getElementById('rel-logMaxSize')?.value || '1024000', 10),
      };
      cache.lock = {
        dir: document.getElementById('rel-lockDir')?.value.trim() ?? '${dataDir}/locks',
        retryCount: Number.parseInt(document.getElementById('rel-lockRetry')?.value || '50', 10),
        waitTime: Number.parseFloat(document.getElementById('rel-lockWait')?.value || '0.2'),
        timeOut: Number.parseFloat(document.getElementById('rel-lockTimeout')?.value || '10'),
      };
    }
    state.releaseDraftCache = cache;
    return cache;
  }

  function collectReleasePayload() {
    const releaseType = el.releaseFormContainer.querySelector('input[name="rel-type"]:checked')?.value === 'static' ? 'static' : 'dynamic';
    const merged = mergeReleaseFormIntoCache(releaseType);
    if (releaseType === 'static') {
      return {
        configVer: '2.1.0',
        release: {
          name: merged.release.name,
          type: 'static',
          description: merged.release.description,
          outputDir: merged.release.outputDir,
        },
        static: {
          pack: Boolean(merged.static.pack),
          clear: Boolean(merged.static.clear),
          sites: Array.isArray(merged.static.sites) ? merged.static.sites : [],
        },
      };
    }
    return {
      configVer: '2.1.0',
      release: {
        name: merged.release.name,
        type: 'dynamic',
        description: merged.release.description,
        outputDir: merged.release.outputDir,
        httpsRedirect: Boolean(merged.release.httpsRedirect),
      },
      server: merged.server,
      sites: merged.sites,
      log: merged.log,
      lock: merged.lock,
    };
  }

  async function saveReleaseConfig() {
    el.releaseErrors.classList.add('hidden');
    const payload = collectReleasePayload();
    try {
      const res = await api('/api/releases', {
        method: 'PUT',
        body: JSON.stringify({
          originalName: state.releaseIsNew ? null : state.releaseSelectedName,
          config: payload,
        }),
      });
      state.releaseList = res.list?.releases || [];
      state.releaseAvailableSites = res.list?.availableSites || state.releaseAvailableSites;
      state.releaseSelectedName = res.saved?.name || payload.release.name;
      state.releaseIsNew = false;
      state.releaseDirty = false;
      el.releaseDirty.classList.add('hidden');
      renderReleaseList();
      renderReleaseForm(res.saved.config, res.saved.path);
      showToast(t('toast.releaseSaved', { name: state.releaseSelectedName }));
      return true;
    } catch (e) {
      el.releaseErrors.textContent = e.message;
      el.releaseErrors.classList.remove('hidden');
      showToast(t('toast.releaseSaveFailed'), true);
      return false;
    }
  }

  async function buildReleasePackage() {
    el.releaseErrors.classList.add('hidden');
    if (state.releaseIsNew || state.releaseDirty) {
      const ok = await saveReleaseConfig();
      if (!ok) return;
    }
    const name = state.releaseSelectedName;
    if (!name) return;
    const isStatic = el.releaseFormContainer.querySelector('input[name="rel-type"]:checked')?.value === 'static';
    const outputOverride = document.getElementById('rel-outputDir')?.value.trim() || null;
    el.btnReleaseBuild.disabled = true;
    try {
      const currentLang = i18n?.getLang?.() || 'en';
      const res = await api('/api/releases/build', {
        method: 'POST',
        body: JSON.stringify({ name, outputDir: outputOverride, openExplorer: true, lang: currentLang }),
      });
      const builtStatic = res.type === 'static' || isStatic;
      el.releaseBuildResult.classList.remove('hidden');
      el.releaseBuildBody.innerHTML = `
        <div><strong>出力先:</strong> <code>${esc(res.outputDir || '')}</code></div>
        <div><strong>生成ファイル数:</strong> ${esc(res.fileCount)} ファイル（対象サイト: ${esc(res.siteCount)} 件）${res.explorerOpened ? ' — エクスプローラーで開きました' : ''}</div>
        <pre class="release-log">${esc(res.log || '')}</pre>
      `;
      showToast(t(builtStatic ? 'toast.releaseStaticBuilt' : 'toast.releaseBuilt', { count: res.fileCount }));
    } catch (e) {
      el.releaseErrors.textContent = e.message;
      el.releaseErrors.classList.remove('hidden');
      showToast(t(isStatic ? 'toast.releaseStaticFailed' : 'toast.releaseBuildFailed'), true);
    } finally {
      el.btnReleaseBuild.disabled = false;
    }
  }

  // ---- Diagnostics ----
  function renderDiag(check) {
    if (!check) return;
    const s = check.summary;
    const total = (s.errorCount || 0) + (s.warningCount || 0);
    el.diagBadge.textContent = String(total);
    el.diagBadge.className = 'badge ' + (s.errorCount > 0 ? 'badge-error' : (s.warningCount > 0 ? 'badge-warn' : 'badge-ok'));

    el.diagSummary.innerHTML = t('diag.summary', {
      groups: s.groupCount,
      contents: s.contentCount,
      errors: s.errorCount,
      warnings: s.warningCount,
      route: s.routeOk ? t('diag.routeOk') : t('diag.routeNg'),
    });

    if (!check.items || check.items.length === 0) {
      el.diagList.innerHTML = `<div class="empty-state">${esc(t('diag.none'))}</div>`;
      return;
    }

    el.diagList.innerHTML = check.items.map(it => {
      const badgeCls = it.severity === 'warning' ? 'badge-warn' : 'badge-error';
      const scopeLabel = it.scope === 'content' ? 'コンテンツ' : (it.scope === 'route' ? 'ルート' : 'グループ');
      return `<div class="diag-item" data-diag-scope="${esc(it.scope)}" data-diag-index="${it.rowIndex}">
        <div class="diag-item-head">
          <span class="badge ${badgeCls}">${esc(it.code)}</span>
          <span class="badge badge-muted">${scopeLabel}</span>
          <span>${esc(it.targetId || `#${it.rowIndex}`)}</span>
        </div>
        <div class="diag-item-msg">${esc(it.message)}</div>
      </div>`;
    }).join('');
  }

  // ---- SSE Auto Refresh & Focus ----
  function connectSse() {
    const es = new EventSource('/api/events');
    es.addEventListener('connected', () => {
      el.sseStatus.className = 'sse-status connected';
      if (el.sseStatusText) el.sseStatusText.textContent = t('sse.connected');
    });
    es.onerror = () => {
      el.sseStatus.className = 'sse-status disconnected';
      if (el.sseStatusText) el.sseStatusText.textContent = t('sse.disconnected');
    };

    const handleReload = (kind, ev) => {
      let data = {};
      try { data = JSON.parse(ev.data || '{}'); } catch (_) {}
      if (data.check) renderDiag(data.check);
      if (data.source === 'gui') {
        markUpdated();
        return;
      }

      // 編集中（Dirty 状態）との競合チェック
      const conflict =
        (kind === 'config' && state.configDirty) ||
        (kind === 'table' && state.detailDirty) ||
        (kind === 'asset' && state.assetDirty && state.asset && Array.isArray(data.paths) && data.paths.includes(state.asset.path));

      if (conflict) {
        state.pendingExternalReload = { kind, data };
        el.conflictText.textContent = t('conflict.externalMessage');
        el.conflictBanner.classList.remove('hidden');
        return;
      }

      applyReload(kind, data);
    };

    es.addEventListener('reload:config', ev => handleReload('config', ev));
    es.addEventListener('reload:table', ev => handleReload('table', ev));
    es.addEventListener('reload:asset', ev => handleReload('asset', ev));
    es.addEventListener('reload:site', ev => {
      let data = {};
      try { data = JSON.parse(ev.data || '{}'); } catch (_) {}
      // 既に同一サイトへ切替済みであれば一覧のみ同期
      if (data.siteDir && data.siteDir === state.currentSitePath) {
        loadSites().catch(() => {});
        return;
      }
      Promise.all([api('/api/site'), api('/api/sites'), api('/api/assets-list')])
        .then(([siteData, sitesPayload, assetsData]) =>
          applySwitchedSiteState(siteData, sitesPayload, assetsData, t('toast.siteSwitchedExternal', { name: siteData.siteName }))
        )
        .catch(() => {});
    });

    es.addEventListener('focus', ev => {
      try {
        const f = JSON.parse(ev.data || '{}');
        applyFocus(f);
      } catch (_) {}
    });
  }

  async function applyReload(kind, data = {}) {
    el.conflictBanner.classList.add('hidden');
    state.pendingExternalReload = null;
    if (kind === 'config') {
      await loadSite(true);
      if (state.siteFiles || state.leftTab === 'files') await loadSiteFiles(true);
      if (state.rightView === 'config') await openConfigView();
      showToast(t('toast.configUpdated'));
    } else if (kind === 'table') {
      await loadSite(true);
      if (state.siteFiles || state.leftTab === 'files') await loadSiteFiles(true);
      showToast(t('toast.tableUpdated'));
    } else if (kind === 'asset') {
      await loadAssetsList();
      if (state.siteFiles || state.leftTab === 'files') await loadSiteFiles(true);
      if (state.rightView === 'page') {
        refreshPagePreview();
      } else if (state.rightView === 'asset' && state.asset) {
        await openAsset(state.asset.path, state.assetMode);
      } else if (state.rightView === 'file' && state.viewingFile && state.fileNodesByPath.has(state.viewingFile.path)) {
        await openGenericFileView(state.fileNodesByPath.get(state.viewingFile.path));
      }
      await loadSite(true);
      showToast(t('toast.assetUpdated'));
    }
  }

  async function applyFocus(f) {
    if (!state.site) await loadSite(false);
    if (f.view === 'config') {
      await openConfigView();
    } else if (f.view === 'asset' && f.assetPath) {
      await openAsset(f.assetPath);
    } else if (f.contentid) {
      selectContentById(f.contentid, true);
    } else if (f.groupid) {
      selectGroupById(f.groupid, true);
    } else {
      setRightView('page');
      refreshPagePreview();
    }
  }

  // ---- Resizers ----
  function initResizers() {
    const startDrag = (resizerEl, bodyClass, ev, onDrag) => {
      if (ev.button !== 0) return;
      ev.preventDefault();
      const pointerId = ev.pointerId;
      document.body.classList.add(bodyClass);
      try {
        resizerEl.setPointerCapture(pointerId);
      } catch (_) {}

      let active = true;
      const cleanup = () => {
        if (!active) return;
        active = false;
        document.body.classList.remove(bodyClass);
        try {
          if (resizerEl.hasPointerCapture(pointerId)) {
            resizerEl.releasePointerCapture(pointerId);
          }
        } catch (_) {}
        resizerEl.removeEventListener('pointermove', onMove);
        resizerEl.removeEventListener('pointerup', cleanup);
        resizerEl.removeEventListener('pointercancel', cleanup);
        resizerEl.removeEventListener('lostpointercapture', cleanup);
        window.removeEventListener('pointerup', cleanup);
        window.removeEventListener('blur', cleanup);
      };
      const onMove = (e) => {
        if (!active) return;
        if (e.buttons === 0) {
          cleanup();
          return;
        }
        onDrag(e);
      };

      resizerEl.addEventListener('pointermove', onMove);
      resizerEl.addEventListener('pointerup', cleanup);
      resizerEl.addEventListener('pointercancel', cleanup);
      resizerEl.addEventListener('lostpointercapture', cleanup);
      window.addEventListener('pointerup', cleanup);
      window.addEventListener('blur', cleanup);
    };

    el.resizerV.addEventListener('pointerdown', (ev) => {
      const startX = ev.clientX;
      const startW = el.leftCol.getBoundingClientRect().width;
      startDrag(el.resizerV, 'resizing-col', ev, (e) => {
        const next = Math.max(220, Math.min(window.innerWidth * 0.6, startW + (e.clientX - startX)));
        el.leftCol.style.width = `${next}px`;
      });
    });

    el.resizerH.addEventListener('pointerdown', (ev) => {
      const startY = ev.clientY;
      const startH = el.treePane.getBoundingClientRect().height;
      const colH = el.leftCol.getBoundingClientRect().height;
      startDrag(el.resizerH, 'resizing-row', ev, (e) => {
        const next = Math.max(140, Math.min(colH - 150, startH + (e.clientY - startY)));
        el.treePane.style.height = `${next}px`;
      });
    });

    el.resizerAssetSplit?.addEventListener('pointerdown', (ev) => {
      if (state.assetMode !== 'split' || !el.assetPreviewWrap) return;
      const isVertical = state.assetSplitDir === 'vertical';
      const stageRect = el.assetStage.getBoundingClientRect();
      const wrapRect = el.assetPreviewWrap.getBoundingClientRect();
      if (isVertical) {
        const startY = ev.clientY;
        const startH = wrapRect.height;
        startDrag(el.resizerAssetSplit, 'resizing-row', ev, (e) => {
          const next = Math.max(120, Math.min(stageRect.height - 120, startH + (e.clientY - startY)));
          el.assetPreviewWrap.style.flex = '0 0 auto';
          el.assetPreviewWrap.style.height = `${next}px`;
          if (assetAce) assetAce.resize();
          scheduleAssetPreviewFit();
        });
      } else {
        const startX = ev.clientX;
        const startW = wrapRect.width;
        startDrag(el.resizerAssetSplit, 'resizing-col', ev, (e) => {
          const next = Math.max(180, Math.min(stageRect.width - 180, startW + (e.clientX - startX)));
          el.assetPreviewWrap.style.flex = '0 0 auto';
          el.assetPreviewWrap.style.width = `${next}px`;
          if (assetAce) assetAce.resize();
          scheduleAssetPreviewFit();
        });
      }
    });

    if (typeof ResizeObserver !== 'undefined' && el.assetIframeViewport) {
      const ro = new ResizeObserver(() => {
        if (state.rightView === 'asset' && state.assetMode === 'split') {
          scheduleAssetPreviewFit();
        }
      });
      ro.observe(el.assetIframeViewport);
    }
  }

  function setSidebarCollapsed(collapsed) {
    const isCollapsed = Boolean(collapsed);
    el.workspace?.classList.toggle('sidebar-collapsed', isCollapsed);
    document.querySelectorAll('[data-sidebar-toggle]').forEach(btn => {
      btn.setAttribute('aria-expanded', isCollapsed ? 'false' : 'true');
    });
    try {
      localStorage.setItem('mghstudio.sidebarCollapsed', isCollapsed ? '1' : '0');
    } catch (_) {}
  }

  function initSidebarToggle() {
    let initialCollapsed = false;
    try {
      initialCollapsed = localStorage.getItem('mghstudio.sidebarCollapsed') === '1';
    } catch (_) {}
    setSidebarCollapsed(initialCollapsed);

    document.querySelectorAll('[data-sidebar-toggle]').forEach(btn => {
      btn.addEventListener('click', () => {
        const currentlyCollapsed = el.workspace?.classList.contains('sidebar-collapsed') ?? false;
        setSidebarCollapsed(!currentlyCollapsed);
      });
    });

    window.addEventListener('keydown', (ev) => {
      if ((ev.ctrlKey || ev.metaKey) && !ev.shiftKey && !ev.altKey && ev.key.toLowerCase() === 'b') {
        const tag = (ev.target?.tagName || '').toLowerCase();
        if (tag === 'input' || tag === 'textarea' || ev.target?.isContentEditable) return;
        ev.preventDefault();
        const currentlyCollapsed = el.workspace?.classList.contains('sidebar-collapsed') ?? false;
        setSidebarCollapsed(!currentlyCollapsed);
      }
    });
  }

  // ---- Event Wiring ----
  function bindEvents() {
    el.navMain.addEventListener('click', () => {
      setRightView('page');
      refreshPagePreview();
    });
    el.navConfig.addEventListener('click', () => openConfigView());
  el.navRelease.addEventListener('click', () => openReleaseView());
  el.releaseList.addEventListener('click', async (ev) => {
    const btn = ev.target.closest('.release-item');
    if (!btn) return;
    const name = btn.dataset.releaseName;
    if (state.releaseDirty && !(await showConfirmModal(t('confirm.discardSwitchRelease')))) return;
    const found = state.releaseList.find(r => (r.fileName || r.name) === name);
    if (found && found.config) {
      state.releaseSelectedName = found.fileName || found.name;
      state.releaseIsNew = false;
      state.releaseDirty = false;
      el.releaseDirty.classList.add('hidden');
      el.releaseErrors.classList.add('hidden');
      el.releaseBuildResult.classList.add('hidden');
      renderReleaseList();
      renderReleaseForm(found.config, found.path || '');
    }
  });
  el.btnReleaseNew.addEventListener('click', async () => {
    if (state.releaseDirty && !(await showConfirmModal(t('confirm.discardNewRelease')))) return;
    state.releaseSelectedName = null;
    state.releaseIsNew = true;
    state.releaseDirty = true;
    el.releaseDirty.classList.remove('hidden');
    el.releaseErrors.classList.add('hidden');
    el.releaseBuildResult.classList.add('hidden');
    renderReleaseList();
    renderReleaseForm(defaultReleaseDraft('new-release'), '(新規作成)');
  });
  el.btnReleaseDup.addEventListener('click', () => {
    const current = collectReleasePayload();
    const copyName = `${current.release.name || 'release'}-copy`;
    current.release.name = copyName;
    current.release.outputDir = `../../../dist/${copyName}`;
    state.releaseSelectedName = null;
    state.releaseIsNew = true;
    state.releaseDirty = true;
    el.releaseDirty.classList.remove('hidden');
    renderReleaseList();
    renderReleaseForm(current, '(複製・未保存)');
  });
  el.btnReleaseDelete.addEventListener('click', async () => {
    if (state.releaseIsNew || !state.releaseSelectedName) return;
    if (!(await showConfirmModal(t('confirm.deleteRelease', { name: state.releaseSelectedName }), { danger: true }))) return;
    try {
      await api('/api/releases', {
        method: 'DELETE',
        body: JSON.stringify({ name: state.releaseSelectedName }),
      });
      showToast(t('toast.releaseDeleted', { name: state.releaseSelectedName }));
      state.releaseSelectedName = null;
      await openReleaseView();
    } catch (e) {
      showToast(e.message, true);
    }
  });
  el.btnReleaseSave.addEventListener('click', () => saveReleaseConfig());
  el.btnReleaseBuild.addEventListener('click', () => buildReleasePackage());
    el.navDiag.addEventListener('click', () => el.diagDrawer.classList.toggle('hidden'));
    el.btnCloseDiag.addEventListener('click', () => el.diagDrawer.classList.add('hidden'));
    el.btnRunCheck.addEventListener('click', async () => {
      try {
        const res = await api('/api/check', { method: 'POST', body: '{}' });
        renderDiag(res);
        showToast(t('toast.checkDone'));
      } catch (e) {
        showToast(e.message, true);
      }
    });

    el.btnReload.addEventListener('click', async () => {
      const tasks = [loadSite(true), loadSites(), loadAssetsList()];
      if (state.siteFiles || state.leftTab === 'files') tasks.push(loadSiteFiles(true));
      await Promise.all(tasks);
      if (state.rightView === 'config') await openConfigView();
      if (state.rightView === 'asset' && state.asset) await openAsset(state.asset.path, state.assetMode);
      if (state.rightView === 'file' && state.viewingFile && state.fileNodesByPath.has(state.viewingFile.path)) {
        await openGenericFileView(state.fileNodesByPath.get(state.viewingFile.path));
      }
      showToast(t('toast.reloaded'));
    });

    // ヘッダー サイト切替・新規作成・削除確認モーダル
    el.siteSelect.addEventListener('change', () => switchSite(el.siteSelect.value));
    el.btnNewSite.addEventListener('click', () => openNewSiteModal());
    el.btnDeleteSite.addEventListener('click', () => openDeleteSiteModal());
    el.inputNewSiteName.addEventListener('input', () => updateNewSitePathPreview());
    el.formNewSite.addEventListener('submit', (ev) => submitNewSite(ev));
    el.btnCloseNewSite.addEventListener('click', () => closeNewSiteModal());
    el.btnCancelNewSite.addEventListener('click', () => closeNewSiteModal());
    el.modalNewSite.addEventListener('click', (ev) => {
      if (ev.target === el.modalNewSite) closeNewSiteModal();
    });
    el.btnCloseDeleteSite.addEventListener('click', () => closeDeleteSiteModal());
    el.btnCancelDeleteSite.addEventListener('click', () => closeDeleteSiteModal());
    el.btnConfirmDeleteSite.addEventListener('click', () => confirmDeleteSite());
    el.modalDeleteSite.addEventListener('click', (ev) => {
      if (ev.target === el.modalDeleteSite) closeDeleteSiteModal();
    });
    document.addEventListener('keydown', (ev) => {
      if (ev.key === 'Escape') {
        if (!el.modalNewSite.classList.contains('hidden')) closeNewSiteModal();
        if (!el.modalDeleteSite.classList.contains('hidden')) closeDeleteSiteModal();
        if (el.modalNewFile && !el.modalNewFile.classList.contains('hidden')) closeNewFileModal();
        if (el.modalDeleteFiles && !el.modalDeleteFiles.classList.contains('hidden')) closeDeleteFilesModal();
        if (el.modalSyntaxWarn && !el.modalSyntaxWarn.classList.contains('hidden')) closeSyntaxWarnModal(true);
        if (el.modalConfirm && !el.modalConfirm.classList.contains('hidden')) resolveConfirmModal(false);
      }
    });

    el.btnCloseConfirm?.addEventListener('click', () => resolveConfirmModal(false));
    el.btnCancelConfirm?.addEventListener('click', () => resolveConfirmModal(false));
    el.btnOkConfirm?.addEventListener('click', () => resolveConfirmModal(true));
    el.modalConfirm?.addEventListener('click', (ev) => {
      if (ev.target === el.modalConfirm) resolveConfirmModal(false);
    });

    el.assetSyntaxStatus?.addEventListener('click', () => {
      if (!assetAce) return;
      const target = state.assetSyntaxErrors[0] || state.assetSyntaxWarnings[0];
      if (!target) return;
      if (state.assetMode === 'preview') setAssetMode('split');
      const row = Number.isFinite(target.row) ? target.row + 1 : 1;
      const col = Number.isFinite(target.column) ? target.column : 0;
      assetAce.focus();
      assetAce.gotoLine(row, col, true);
    });
    el.btnCloseSyntaxWarn?.addEventListener('click', () => closeSyntaxWarnModal(true));
    el.btnCancelSyntaxWarn?.addEventListener('click', () => closeSyntaxWarnModal(true));
    el.modalSyntaxWarn?.addEventListener('click', (ev) => {
      if (ev.target === el.modalSyntaxWarn) closeSyntaxWarnModal(true);
    });
    el.btnConfirmForceSave?.addEventListener('click', () => {
      closeSyntaxWarnModal(false);
      saveCurrentAsset(true);
    });

    // 左ペインタブ切替（ページ一覧 / ファイル一覧）
    el.leftTabPages?.addEventListener('click', () => setLeftTab('pages'));
    el.leftTabFiles?.addEventListener('click', () => setLeftTab('files'));

    // ファイル一覧：検索・未参照フィルタ・複数選択・新規作成・削除
    el.btnTreeExpandToggle?.addEventListener('click', () => togglePageTreeExpandAll());
    el.btnFileTreeExpandToggle?.addEventListener('click', () => toggleFileTreeExpandAll());
    el.fileTreeSearch?.addEventListener('input', () => {
      state.fileTreeQuery = el.fileTreeSearch.value;
      renderFileTree();
    });
    el.btnFilterUnreferenced?.addEventListener('click', () => {
      state.fileTreeUnreferencedOnly = !state.fileTreeUnreferencedOnly;
      renderFileTree();
    });
    el.btnSelectUnreferenced?.addEventListener('click', () => {
      const visibleRows = buildVisibleFileTreeRows();
      for (const r of visibleRows) {
        if (r.type === 'file' && r.unreferenced && r.deletable) {
          state.checkedFilePaths.add(r.path);
        }
      }
      renderFileTree();
    });
    el.btnClearFileSelection?.addEventListener('click', () => {
      state.checkedFilePaths.clear();
      state.lastCheckedFilePath = null;
      renderFileTree();
    });
    el.btnNewFile?.addEventListener('click', () => openNewFileModal());
    el.btnDeleteFiles?.addEventListener('click', () => openDeleteFilesModal());

    el.selectNewFileTemplate?.addEventListener('change', () => {
      const kind = el.selectNewFileTemplate.value;
      if (!state.selectedDirPath) {
        el.inputNewFileDir.value = defaultDirForTemplateKind(kind);
      }
      el.inputNewFileName.placeholder = `例: sample${defaultExtForTemplateKind(kind)}`;
      updateNewFilePathPreview();
    });
    el.inputNewFileDir?.addEventListener('input', () => updateNewFilePathPreview());
    el.inputNewFileName?.addEventListener('input', () => updateNewFilePathPreview());
    el.formNewFile?.addEventListener('submit', (ev) => submitNewFile(ev));
    el.btnCloseNewFile?.addEventListener('click', () => closeNewFileModal());
    el.btnCancelNewFile?.addEventListener('click', () => closeNewFileModal());
    el.modalNewFile?.addEventListener('click', (ev) => {
      if (ev.target === el.modalNewFile) closeNewFileModal();
    });

    el.btnCloseDeleteFiles?.addEventListener('click', () => closeDeleteFilesModal());
    el.btnCancelDeleteFiles?.addEventListener('click', () => closeDeleteFilesModal());
    el.btnConfirmDeleteFiles?.addEventListener('click', () => confirmDeleteFiles());
    el.modalDeleteFiles?.addEventListener('click', (ev) => {
      if (ev.target === el.modalDeleteFiles) closeDeleteFilesModal();
    });

    el.fileTreeContainer?.addEventListener('click', (ev) => {
      const chk = ev.target.closest('[data-file-check]');
      if (chk) {
        ev.stopPropagation();
        const path = chk.dataset.fileCheck;
        if (!path || chk.disabled) return;
        const checked = chk.checked;
        if (ev.shiftKey && state.lastCheckedFilePath) {
          const fileRows = buildVisibleFileTreeRows().filter(r => r.type === 'file' && r.deletable);
          const a = fileRows.findIndex(r => r.path === state.lastCheckedFilePath);
          const b = fileRows.findIndex(r => r.path === path);
          if (a >= 0 && b >= 0) {
            const [start, end] = a < b ? [a, b] : [b, a];
            for (let i = start; i <= end; i++) {
              if (checked) state.checkedFilePaths.add(fileRows[i].path);
              else state.checkedFilePaths.delete(fileRows[i].path);
            }
            renderFileTree();
            return;
          }
        }
        if (checked) state.checkedFilePaths.add(path);
        else state.checkedFilePaths.delete(path);
        state.lastCheckedFilePath = path;
        updateFileSelectionButtons();
        return;
      }
      const toggle = ev.target.closest('[data-file-dir-toggle]');
      if (toggle) {
        const dirPath = toggle.dataset.fileDirToggle;
        if (state.collapsedDirs.has(dirPath)) state.collapsedDirs.delete(dirPath);
        else state.collapsedDirs.add(dirPath);
        renderFileTree();
        return;
      }
      const node = ev.target.closest('[data-file-node]');
      if (!node) return;
      const nodeType = node.dataset.fileNode;
      const path = node.dataset.path;
      if (nodeType === 'dir') {
        state.selectedDirPath = path;
        state.selectedFilePath = null;
        if (state.collapsedDirs.has(path)) state.collapsedDirs.delete(path);
        else state.collapsedDirs.add(path);
        renderFileTree();
        renderFileReferences();
      } else if (nodeType === 'file') {
        selectSiteFile(path, true);
      }
    });

    el.fileRefsContainer?.addEventListener('click', (ev) => {
      const link = ev.target.closest('[data-file-ref-idx]');
      if (!link) return;
      ev.preventDefault();
      const idx = Number(link.dataset.fileRefIdx);
      const refs = state.siteFiles?.references?.[state.selectedFilePath] || [];
      const ref = refs[idx];
      if (!ref) return;
      if (ref.sourceType === 'table_content' && ref.contentid) {
        setLeftTab('pages');
        selectContentById(ref.contentid, true);
      } else if (ref.sourceType === 'config' || ref.sourceType === 'system') {
        openConfigView(String(ref.sourcePath || '').includes('mghstudio') ? 'studio' : 'site');
      } else if (ref.sourcePath && state.fileNodesByPath.has(ref.sourcePath)) {
        selectSiteFile(ref.sourcePath, true);
      }
    });

    el.btnFileBackPage?.addEventListener('click', () => {
      setRightView('page');
      refreshPagePreview();
    });
    el.btnFileOpenConfig?.addEventListener('click', () => openConfigView('site'));

    el.btnConflictReload.addEventListener('click', () => {
      state.detailDirty = false;
      state.assetDirty = false;
      state.configDirty = false;
      el.assetDirty.classList.add('hidden');
      el.configDirty.classList.add('hidden');
      if (state.pendingExternalReload) {
        applyReload(state.pendingExternalReload.kind, state.pendingExternalReload.data);
      }
    });
    el.btnConflictKeep.addEventListener('click', () => {
      el.conflictBanner.classList.add('hidden');
      state.pendingExternalReload = null;
    });
    el.btnLegacyUpgrade?.addEventListener('click', () => openConfigUpgradeModal());
    el.btnLegacyDismiss?.addEventListener('click', () => {
      const siteKey = state.site?.siteDir || state.site?.siteName || '';
      if (siteKey) legacyDismissedSites.add(siteKey);
      el.legacyConfigBanner?.classList.add('hidden');
    });
    el.btnCloseConfigUpgrade?.addEventListener('click', () => closeConfigUpgradeModal());
    el.btnCancelConfigUpgrade?.addEventListener('click', () => closeConfigUpgradeModal());
    el.btnConfirmConfigUpgrade?.addEventListener('click', () => executeConfigUpgrade());

    el.btnToggleMode.addEventListener('click', () => {
      state.treeGroupsOnly = !state.treeGroupsOnly;
      el.btnToggleMode.textContent = state.treeGroupsOnly ? t('tree.modeGroups') : t('tree.modeAll');
      renderTree();
    });
    el.treeSearch.addEventListener('input', () => {
      state.treeQuery = el.treeSearch.value;
      renderTree();
    });

    el.btnAddGroup.addEventListener('click', () => {
      const parentId = state.selected?.type === 'group' ? state.selected.id : 'root';
      const parent = state.site?.groups?.find(g => g.groupid === parentId);
      const level = parent ? Number(parent.level || 0) + 1 : 1;
      state.detailEditMode = true;
      renderGroupForm({ level, parent: parentId, groupid: '', caption: '', option: { menuDropdown: false, menuBarPages: false, groupMenuPages: false }, url: '', target: '_top' }, null);
    });
    el.btnAddContent.addEventListener('click', () => {
      let gid = '';
      if (state.selected?.type === 'group') gid = state.selected.id;
      else if (state.selected?.type === 'content') gid = state.site?.contents?.[state.selected.index]?.raw?.groupid || '';
      if (!gid && state.site?.groups?.length) gid = state.site.groups[Math.min(1, state.site.groups.length - 1)].groupid || 'root';
      state.detailEditMode = true;
      renderContentForm({
        groupid: gid,
        pageid: '',
        template: '${template}/page.html',
        contents: {
          ja: {
            caption: '',
            default: true,
            lastupd: new Date().toISOString().slice(0, 10).replace(/-/g, '/'),
            content1: '',
          },
        },
      }, null);
    });

    el.treeContainer.addEventListener('click', (ev) => {
      const toggle = ev.target.closest('[data-toggle]');
      if (toggle) {
        const key = toggle.dataset.toggle;
        if (state.collapsedGroups.has(key)) state.collapsedGroups.delete(key);
        else state.collapsedGroups.add(key);
        renderTree();
        return;
      }
      const node = ev.target.closest('.tree-node');
      if (!node) return;
      const idx = Number(node.dataset.index);
      if (node.dataset.type === 'group') selectGroup(idx, true);
      else selectContent(idx, true);
    });

    el.detailContainer.addEventListener('click', (ev) => {
      const link = ev.target.closest('[data-open-asset]');
      if (link) {
        ev.preventDefault();
        openAsset(link.dataset.openAsset);
        return;
      }
      const createBtn = ev.target.closest('[data-create-asset]');
      if (createBtn) {
        openAsset(createBtn.dataset.createAsset, 'source');
        return;
      }
      const jumpBtn = ev.target.closest('[data-jump-content]');
      if (jumpBtn) {
        selectContent(Number(jumpBtn.dataset.jumpContent), true);
      }
    });

    el.viewportSwitcher.addEventListener('click', (ev) => {
      const btn = ev.target.closest('.seg-btn');
      if (!btn) return;
      el.viewportSwitcher.querySelectorAll('.seg-btn').forEach(b => b.classList.remove('active'));
      btn.classList.add('active');
      const w = btn.dataset.width || '100%';
      const resp = state.site?.responsive;
      let targetWidth = w;
      let nextDevice = 'pc';
      if (w === '768px') {
        nextDevice = 'tablet';
        if (resp && Number.isInteger(resp.tabletMaxWidth) && Number.isInteger(resp.mobileMaxWidth)) {
          targetWidth = `${Math.min(resp.tabletMaxWidth, Math.max(resp.mobileMaxWidth + 1, 768))}px`;
        }
      } else if (w === '390px') {
        nextDevice = 'mobile';
        if (resp && Number.isInteger(resp.mobileMaxWidth)) {
          targetWidth = `${Math.min(resp.mobileMaxWidth, 390)}px`;
        }
      }
      el.pageIframe.style.width = targetWidth;
      if (state.previewDevice !== nextDevice) {
        state.previewDevice = nextDevice;
        refreshPagePreview();
      }
    });

    el.btnToggleMergedSource.addEventListener('click', () => {
      state.showMergedSource = !state.showMergedSource;
      el.btnToggleMergedSource.classList.toggle('btn-primary', state.showMergedSource);
      refreshPagePreview();
    });

    el.btnBackPage.addEventListener('click', () => {
      setRightView('page');
      refreshPagePreview();
    });

    el.pageIframe.addEventListener('load', () => {
      try {
        setDocTitleText(el.pageDocTitle, el.pageIframe.contentDocument?.title ?? '');
      } catch (_) {
        setDocTitleText(el.pageDocTitle, '');
      }
    });

    let assetScrollSyncSource = null;
    let assetScrollSyncTimer = null;

    function releaseAssetScrollSync() {
      clearTimeout(assetScrollSyncTimer);
      assetScrollSyncTimer = setTimeout(() => {
        assetScrollSyncSource = null;
      }, 60);
    }

    function getEditorScrollMetrics() {
      if (assetAce) {
        const session = assetAce.getSession();
        const renderer = assetAce.renderer;
        const max = Math.max(0, (renderer?.layerConfig?.maxHeight || 0) - (renderer?.$size?.scrollerHeight || 0));
        return { top: session.getScrollTop(), max };
      }
      return {
        top: el.assetEditor.scrollTop,
        max: Math.max(0, el.assetEditor.scrollHeight - el.assetEditor.clientHeight),
      };
    }

    function setEditorScrollTop(top) {
      if (assetAce) {
        assetAce.getSession().setScrollTop(top);
      } else {
        el.assetEditor.scrollTop = top;
      }
    }

    function syncPreviewFromEditor() {
      if (state.assetMode !== 'split' || !el.chkScrollSync?.checked || assetScrollSyncSource === 'preview') return;
      const ed = getEditorScrollMetrics();
      if (ed.max <= 0) return;
      const ratio = Math.min(1, Math.max(0, ed.top / ed.max));
      try {
        const win = el.assetIframe.contentWindow;
        if (!win) return;
        assetScrollSyncSource = 'editor';
        if (PREVIEW_ORIGIN !== window.location.origin) {
          win.postMessage({ type: 'mghstudio:scrollTo', ratio }, PREVIEW_ORIGIN);
          releaseAssetScrollSync();
          return;
        }
        const doc = el.assetIframe.contentDocument;
        if (!doc) return;
        const scroller = doc.scrollingElement || doc.documentElement || doc.body;
        if (!scroller) return;
        const maxPreview = scroller.scrollHeight - win.innerHeight;
        if (maxPreview <= 0) return;
        win.scrollTo(win.scrollX, Math.round(ratio * maxPreview));
        releaseAssetScrollSync();
      } catch (_) {}
    }

    function syncEditorFromPreview() {
      if (state.assetMode !== 'split' || !el.chkScrollSync?.checked || assetScrollSyncSource === 'editor') return;
      try {
        const win = el.assetIframe.contentWindow;
        const doc = el.assetIframe.contentDocument;
        if (!win || !doc) return;
        const scroller = doc.scrollingElement || doc.documentElement || doc.body;
        if (!scroller) return;
        const ed = getEditorScrollMetrics();
        const maxPreview = scroller.scrollHeight - win.innerHeight;
        if (ed.max <= 0 || maxPreview <= 0) return;
        const ratio = Math.min(1, Math.max(0, scroller.scrollTop / maxPreview));
        assetScrollSyncSource = 'preview';
        setEditorScrollTop(Math.round(ratio * ed.max));
        releaseAssetScrollSync();
      } catch (_) {}
    }

    onAceEditorScroll = syncPreviewFromEditor;
    el.assetEditor.addEventListener('scroll', syncPreviewFromEditor, { passive: true });
    el.chkScrollSync?.addEventListener('change', () => {
      if (el.chkScrollSync.checked) {
        syncPreviewFromEditor();
      }
    });

    el.assetIframe.addEventListener('load', () => {
      try {
        setDocTitleText(el.assetDocTitle, el.assetIframe.contentDocument?.title ?? '');
        const win = el.assetIframe.contentWindow;
        if (win) {
          win.addEventListener('scroll', syncEditorFromPreview, { passive: true });
          if (state.assetMode === 'split' && el.assetEditor.scrollTop > 0) {
            syncPreviewFromEditor();
          }
        }
      } catch (_) {
        setDocTitleText(el.assetDocTitle, '');
      }
      scheduleAssetPreviewFit();
      setTimeout(() => scheduleAssetPreviewFit(), 250);
    });

    el.assetModeTabs.addEventListener('click', (ev) => {
      const btn = ev.target.closest('.seg-btn');
      if (!btn) return;
      setAssetMode(btn.dataset.mode);
    });

    el.btnAssetSplitDir?.addEventListener('click', () => {
      state.assetSplitDir = state.assetSplitDir === 'vertical' ? 'horizontal' : 'vertical';
      try {
        localStorage.setItem('mghstudio.assetSplitDir', state.assetSplitDir);
      } catch (_) {}
      resetAssetSplitSize();
      setAssetMode('split');
    });

    el.chkAssetFit?.addEventListener('change', () => {
      scheduleAssetPreviewFit();
    });

    const onInvisibleToggle = () => {
      state.invEol = Boolean(el.chkInvEol?.checked);
      state.invSpace = Boolean(el.chkInvSpace?.checked);
      state.invTab = Boolean(el.chkInvTab?.checked);
      try {
        localStorage.setItem('mghstudio.invEol', state.invEol ? '1' : '0');
        localStorage.setItem('mghstudio.invSpace', state.invSpace ? '1' : '0');
        localStorage.setItem('mghstudio.invTab', state.invTab ? '1' : '0');
      } catch (_) {}
      applyInvisiblesSettings();
    };
    el.chkInvEol?.addEventListener('change', onInvisibleToggle);
    el.chkInvSpace?.addEventListener('change', onInvisibleToggle);
    el.chkInvTab?.addEventListener('change', onInvisibleToggle);

    el.btnCopyPageRef?.addEventListener('click', () => {
      copyTextToClipboard(el.pageRefValue?.textContent || '');
    });
    el.btnCopyAssetPath?.addEventListener('click', () => {
      copyTextToClipboard(el.assetRelPath?.textContent || '');
    });
    el.btnCopyFilePath?.addEventListener('click', () => {
      copyTextToClipboard(el.fileViewRelPath?.textContent || '');
    });

    el.chkMghMarkers.addEventListener('change', () => refreshAssetPreview());
    el.btnSaveAsset.addEventListener('click', () => saveCurrentAsset(false));
    el.assetEditor.addEventListener('input', () => {
      state.assetDirty = true;
      el.assetDirty.classList.remove('hidden');
    });
    el.assetEditor.addEventListener('keydown', (ev) => {
      if ((ev.ctrlKey || ev.metaKey) && ev.key.toLowerCase() === 's') {
        ev.preventDefault();
        saveCurrentAsset(false);
      }
    });

    el.btnConfigSave.addEventListener('click', () => saveConfig());
    el.btnConfigReset.addEventListener('click', () => openConfigView(state.configScope));
    el.configScopeTabs.addEventListener('click', async (ev) => {
      const btn = ev.target.closest('.scope-tab');
      if (!btn || btn.dataset.scope === state.configScope) return;
      if (state.configDirty && !(await showConfirmModal(t('confirm.discardSwitchTab')))) {
        return;
      }
      openConfigView(btn.dataset.scope);
    });

    el.diagList.addEventListener('click', (ev) => {
      const item = ev.target.closest('.diag-item');
      if (!item) return;
      const scope = item.dataset.diagScope;
      const idx = Number(item.dataset.diagIndex);
      if (scope === 'content') selectContent(idx, true);
      else selectGroup(idx, true);
    });

    // プレビュー iframe 内のリンククリック・メタ情報・スクロール同期
    window.addEventListener('message', (ev) => {
      if (ev.origin !== PREVIEW_ORIGIN && ev.origin !== window.location.origin) return;
      if (ev.source !== el.pageIframe.contentWindow && ev.source !== el.assetIframe.contentWindow) return;
      if (!ev.data || typeof ev.data !== 'object') return;
      if (ev.data.type === 'mghstudio:meta') {
        if (ev.data.scope === 'page' && ev.source === el.pageIframe.contentWindow) {
          setDocTitleText(el.pageDocTitle, String(ev.data.title || ''));
        } else if (ev.data.scope === 'asset' && ev.source === el.assetIframe.contentWindow) {
          setDocTitleText(el.assetDocTitle, String(ev.data.title || ''));
          if (typeof ev.data.contentWidth === 'number' && ev.data.contentWidth > 0) {
            lastAssetContentWidth = ev.data.contentWidth;
            scheduleAssetPreviewFit();
          }
        }
        return;
      }
      if (ev.data.type === 'mghstudio:scroll' && ev.source === el.assetIframe.contentWindow) {
        if (state.assetMode !== 'split' || !el.chkScrollSync?.checked || assetScrollSyncSource === 'editor') return;
        if (typeof ev.data.ratio !== 'number') return;
        const ed = getEditorScrollMetrics();
        if (ed.max <= 0) return;
        assetScrollSyncSource = 'preview';
        setEditorScrollTop(Math.round(Math.min(1, Math.max(0, ev.data.ratio)) * ed.max));
        releaseAssetScrollSync();
        return;
      }
      if (ev.data.type === 'mghstudio:navigate' && ev.data.contentid) {
        if (!selectContentById(ev.data.contentid, true)) {
          state.activePreviewContentId = ev.data.contentid;
          refreshPagePreview();
        }
        return;
      }
      if (ev.data.type === 'mghstudio:openAsset' && ev.data.path) {
        if (state.assetDirty) {
          showConfirmModal(t('confirm.discardSwitchTab')).then((ok) => {
            if (ok) openAsset(String(ev.data.path), state.assetMode || 'preview');
          });
          return;
        }
        openAsset(String(ev.data.path), state.assetMode || 'preview');
      }
    });
  }

  // ---- Language Switcher ----
  function renderLangSwitcher() {
    if (!i18n || !el.langMenu || !el.langBtnLabel) return;
    const current = i18n.getLangMeta();
    el.langBtnLabel.textContent = current.label;
    el.langMenu.innerHTML = i18n.LANGS.map(lang => `
      <li role="option" aria-selected="${lang.code === current.code ? 'true' : 'false'}">
        <button type="button" class="lang-option${lang.code === current.code ? ' active' : ''}" data-lang="${esc(lang.code)}">
          ${esc(lang.label)}
        </button>
      </li>
    `).join('');
  }

  function closeLangMenu() {
    if (!el.langMenu || !el.btnLangToggle) return;
    el.langMenu.classList.add('hidden');
    el.btnLangToggle.setAttribute('aria-expanded', 'false');
  }

  function applyLanguage() {
    if (!i18n) return;
    i18n.applyI18n(document);
    renderLangSwitcher();
    if (el.btnToggleMode) {
      el.btnToggleMode.textContent = state.treeGroupsOnly ? t('tree.modeGroups') : t('tree.modeAll');
    }
    if (el.sseStatusText) {
      if (el.sseStatus.classList.contains('connected')) {
        el.sseStatusText.textContent = t('sse.connected');
      } else if (el.sseStatus.classList.contains('disconnected')) {
        el.sseStatusText.textContent = t('sse.disconnected');
      } else {
        el.sseStatusText.textContent = t('sse.connecting');
      }
    }
    if (state.site) {
      markUpdated();
      renderDetail();
      updatePageTreeExpandButton();
      if (state.site.check) renderDiag(state.site.check);
    }
    if (state.siteFiles) {
      if (el.fileSummaryLabel) {
        el.fileSummaryLabel.textContent = t('files.summaryCount', { count: state.siteFiles.summary?.totalFiles || 0 });
      }
      renderFileTree();
      renderFileReferences();
    } else {
      updateFileTreeExpandButton();
    }
    if (state.asset && el.assetKindBadge) {
      const kindMap = {
        template: [t('asset.kindTemplate'), 'badge-template'],
        content: [t('asset.kindContent'), 'badge-content'],
        banner: [t('asset.kindBanner'), 'badge-banner'],
      };
      const [kLabel, kCls] = kindMap[state.asset.kind] || ['HTML', 'badge-muted'];
      el.assetKindBadge.textContent = kLabel;
      el.assetKindBadge.className = 'badge ' + kCls;
    }
    if (el.pageDocTitle?.classList.contains('is-empty')) {
      el.pageDocTitle.textContent = t('preview.titleUnset');
    }
    if (el.assetDocTitle?.classList.contains('is-empty')) {
      el.assetDocTitle.textContent = t('preview.titleUnset');
    }
    if (state.configData && !state.configDirty) {
      renderConfigForm(state.configData);
    }
    updateAssetSplitDirButton();
    updateAssetSyntaxStatus();
  }

  function initLangSwitcher() {
    if (!i18n || !el.langSwitcher) return;
    renderLangSwitcher();
    el.btnLangToggle?.addEventListener('click', (ev) => {
      ev.stopPropagation();
      const willOpen = el.langMenu.classList.contains('hidden');
      el.langMenu.classList.toggle('hidden', !willOpen);
      el.btnLangToggle.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
    });
    el.langMenu?.addEventListener('click', (ev) => {
      const btn = ev.target.closest('.lang-option');
      if (!btn) return;
      i18n.setLang(btn.dataset.lang);
      applyLanguage();
      closeLangMenu();
    });
    document.addEventListener('click', (ev) => {
      if (!el.langSwitcher.contains(ev.target)) {
        closeLangMenu();
      }
    });
    document.addEventListener('keydown', (ev) => {
      if (ev.key === 'Escape') closeLangMenu();
    });
  }

  // ---- Boot ----
  async function boot() {
    try {
      const savedDir = localStorage.getItem('mghstudio.assetSplitDir');
      if (savedDir === 'vertical' || savedDir === 'horizontal') {
        state.assetSplitDir = savedDir;
      }
      const savedEol = localStorage.getItem('mghstudio.invEol');
      if (savedEol === '0' || savedEol === '1') state.invEol = savedEol === '1';
      const savedSpace = localStorage.getItem('mghstudio.invSpace');
      if (savedSpace === '0' || savedSpace === '1') state.invSpace = savedSpace === '1';
      const savedTab = localStorage.getItem('mghstudio.invTab');
      if (savedTab === '0' || savedTab === '1') state.invTab = savedTab === '1';
    } catch (_) {}
    if (el.chkInvEol) el.chkInvEol.checked = state.invEol;
    if (el.chkInvSpace) el.chkInvSpace.checked = state.invSpace;
    if (el.chkInvTab) el.chkInvTab.checked = state.invTab;
    initLangSwitcher();
    applyLanguage();
    initAceEditors();
    initResizers();
    initSidebarToggle();
    bindEvents();
    connectSse();
    await Promise.all([loadSite(false), loadSites(), loadAssetsList()]);

    // URL クエリパラメータで初期表示対象が指定されていれば適用
    const params = new URLSearchParams(window.location.search);
    const view = params.get('view');
    const contentid = params.get('contentid');
    const groupid = params.get('groupid');
    const asset = params.get('asset');
    if (view === 'config') {
      await openConfigView();
    } else if (view === 'asset' && asset) {
      await openAsset(asset);
    } else if (contentid) {
      selectContentById(contentid, true);
    } else if (groupid) {
      selectGroupById(groupid, true);
    }
  }

  boot().catch(e => showToast(t('toast.initError', { message: e.message }), true));
})();
