(() => {
  'use strict';

  const root = document.querySelector('[data-reader-root]');
  if (!root || root.dataset.readerWorkspaceReady === 'true') return;
  root.dataset.readerWorkspaceReady = 'true';

  const toolbar = root.querySelector('.farast-reader-toolbar');
  if (!toolbar) return;

  const loaded = new Map();
  const ready = new Set();
  const panelFor = new Map();
  const tabLabels = [
    ['study', 'مطالعه', 'fa-book-open'],
    ['annotate', 'حاشیه‌نویسی', 'fa-pen-to-square'],
    ['preferences', 'تنظیمات', 'fa-sliders'],
    ['audio', 'شنیدن', 'fa-headphones'],
    ['discussion', 'گفت‌وگو', 'fa-comments']
  ];

  const hub = document.createElement('section');
  hub.className = 'farast-reader-hub';
  hub.setAttribute('aria-label', 'محیط یکپارچه خوانشگر');

  const nav = document.createElement('nav');
  nav.className = 'farast-reader-hub-nav';
  nav.setAttribute('aria-label', 'بخش‌های محیط مطالعه');
  nav.setAttribute('role', 'tablist');

  const panels = document.createElement('div');
  panels.className = 'farast-reader-hub-panels';

  const status = document.createElement('p');
  status.className = 'farast-reader-hub-status';
  status.setAttribute('role', 'status');
  status.setAttribute('aria-live', 'polite');
  status.hidden = true;

  const makePanel = (key, label) => {
    const panel = document.createElement('section');
    panel.className = 'farast-reader-hub-panel';
    panel.id = 'reader-hub-panel-' + key;
    panel.dataset.readerHubPanel = key;
    panel.setAttribute('aria-label', label);
    panel.setAttribute('aria-labelledby', 'reader-hub-tab-' + key);
    panel.setAttribute('role', 'tabpanel');
    panel.hidden = key !== 'study';
    panels.append(panel);
    panelFor.set(key, panel);
    return panel;
  };

  const studyPanel = makePanel('study', 'ابزارهای اصلی مطالعه');
  const studyHint = document.createElement('p');
  studyHint.className = 'farast-reader-hub-empty';
  studyHint.textContent = 'برای مطالعه از کنترل‌های بالای صفحه استفاده کنید؛ ابزارهای تخصصی در بخش‌های دیگر این محیط، فقط هنگام نیاز بارگذاری می‌شوند.';
  studyPanel.append(studyHint);
  makePanel('annotate', 'ابزارهای حاشیه‌نویسی');
  makePanel('preferences', 'تنظیمات مطالعه');
  makePanel('audio', 'پخش و همگام‌سازی صوت');
  const discussionPanel = makePanel('discussion', 'گفت‌وگوهای سند');

  const displayGroups = [...toolbar.querySelectorAll(':scope > .farast-reader-toolgroup')];
  if (displayGroups.length >= 5) {
    const displayPanel = document.createElement('details');
    displayPanel.className = 'farast-reader-display-controls';
    const summary = document.createElement('summary');
    summary.textContent = 'تنظیمات نمایش صفحه';
    const content = document.createElement('div');
    content.className = 'farast-reader-display-controls-content';
    content.append(displayGroups[2], displayGroups[4]);
    displayPanel.append(summary, content);
    const helpButton = document.createElement('button');
    helpButton.type = 'button';
    helpButton.className = 'reader-tool reader-tool-wide farast-reader-help-launch';
    helpButton.textContent = 'راهنمای میان‌برها';
    helpButton.addEventListener('click', async () => {
      try {
        await openHelp();
      } catch (error) {
        console.error('[FARAST Reader help]', error);
        setStatus('بارگذاری راهنمای میان‌برها ناموفق بود.');
      }
    });
    panelFor.get('preferences').append(displayPanel, helpButton);
  }

  const setStatus = (message, visible = true) => {
    status.textContent = message;
    status.hidden = !visible;
  };

  const loadModule = path => {
    if (!loaded.has(path)) {
      const promise = import(path).then(module => {
        ready.add(path);
        return module;
      }).catch(error => {
        loaded.delete(path);
        throw error;
      });
      loaded.set(path, promise);
    }
    return loaded.get(path);
  };

  const ensureAnnotations = async () => {
    await loadModule('/js/farast-reader-annotations.js?v=20261212workspace1');
    await loadModule('/js/farast-reader-studio.js?v=20261212workspace1');
    await loadModule('/js/farast-reader-ink-pressure.js?v=20261212workspace1');
    placeOwnedPanels();
    if (!root.querySelector('.farast-reader-annotation-panel')) {
      throw new Error('پنل حاشیه‌نویسی ساخته نشد.');
    }
  };

  const ensurePreferences = async () => {
    await loadModule('/js/farast-reader-personal-tools.js?v=20261212workspace5');
    if (window.FarastReaderPersonalToolsReady) await window.FarastReaderPersonalToolsReady;
    placeOwnedPanels();
    if (!root.querySelector('.farast-reader-preferences-panel')) {
      throw new Error('پنل تنظیمات مطالعه ساخته نشد.');
    }
  };

  const openHelp = async () => {
    await loadModule('/js/farast-reader-help.js?v=20261212workspace1');
    root.querySelector('#reader-shortcuts-help')?.click();
  };

  const ensureDiscussions = () => loadModule('/js/farast-reader-discussions.js?v=20261212workspace1');

  const ensureAudio = async () => {
    const hasPageAudio = [...root.querySelectorAll('.farast-reader-page-item')].some(item => item.dataset.audioUrl);
    const hasDocumentAudio = Boolean(root.dataset.readerAudioUrl || root.dataset.readerAudioPollUrl || root.dataset.readerAudioStatus);
    if (hasPageAudio) await loadModule('/js/farast-reader-audio.js?v=20261212workspace2');
    if (hasDocumentAudio) await loadModule('/js/farast-reader-document-audio.js?v=20261212workspace1');
    placeOwnedPanels();
    const audioPanel = panelFor.get('audio');
    const dock = root.querySelector('.farast-audio-dock,[data-reader-audio]');
    const pending = root.querySelector('[data-reader-audio-pending]');
    if (dock && dock.parentElement !== audioPanel) audioPanel.append(dock);
    if (!dock && (!pending || pending.hidden)) {
      const empty = document.createElement('p');
      empty.className = 'farast-reader-hub-empty';
      if (pending && !pending.hidden) {
        empty.textContent = 'وضعیت آماده‌سازی صوت در نوار وضعیت بالای خوانشگر نمایش داده می‌شود.';
      } else if (root.dataset.readerAudioStatus === 'pending') {
        empty.textContent = 'نسخه صوتی سند در حال آماده‌سازی است. پس از تکمیل، این بخش فعال می‌شود.';
      } else if (hasPageAudio || hasDocumentAudio) {
        empty.textContent = 'اطلاعات صوت یا زمان‌بندی همگام‌سازی کامل نیست؛ نسخه متنی سند همچنان قابل مطالعه است.';
      } else {
        empty.textContent = 'برای این سند هنوز نسخه صوتی آماده نشده است.';
      }
      audioPanel.replaceChildren(empty);
    }
  };

  const placeOwnedPanels = () => {
    const annotation = root.querySelector('.farast-reader-annotation-panel');
    const preferences = root.querySelector('.farast-reader-preferences-panel');
    if (annotation && annotation.parentElement !== panelFor.get('annotate')) {
      panelFor.get('annotate').append(annotation);
    }
    if (preferences && preferences.parentElement !== panelFor.get('preferences')) {
      panelFor.get('preferences').append(preferences);
    }
    const audio = root.querySelector('.farast-audio-dock,[data-reader-audio]');
    if (audio?.classList.contains('is-playing')) {
      if (audio.parentElement !== root) root.append(audio);
    } else if (audio && audio.parentElement !== panelFor.get('audio')) {
      panelFor.get('audio').append(audio);
    }
    const annotationDetails = root.querySelector('.farast-reader-annotation-panel');
    const preferencesDetails = root.querySelector('.farast-reader-preferences-panel');
    if (annotationDetails) annotationDetails.open = !panelFor.get('annotate').hidden;
    if (preferencesDetails) preferencesDetails.open = !panelFor.get('preferences').hidden;
  };

  const selectionActions = document.createElement('div');
  selectionActions.className = 'farast-reader-selection-actions';
  selectionActions.setAttribute('role', 'toolbar');
  selectionActions.setAttribute('aria-label', 'عملیات روی متن انتخاب‌شده');
  selectionActions.hidden = true;
  const makeSelectionAction = (action, label, icon) => {
    const button = document.createElement('button');
    button.type = 'button';
    button.dataset.readerSelectionAction = action;
    button.title = label;
    button.setAttribute('aria-label', label);
    button.innerHTML = '<i class="fa-solid ' + icon + '" aria-hidden="true"></i><span></span>';
    button.querySelector('span').textContent = label;
    selectionActions.append(button);
  };
  makeSelectionAction('highlight', 'هایلایت', 'fa-highlighter');
  makeSelectionAction('note', 'یادداشت', 'fa-note-sticky');
  root.append(selectionActions);

  let selectedRange = null;
  let selectedLayer = null;
  let selectedText = '';
  let selectionFrame = 0;
  const hideSelectionActions = () => {
    selectionActions.hidden = true;
    selectedRange = null;
    selectedLayer = null;
    selectedText = '';
  };
  const updateSelectionActions = () => {
    selectionFrame = 0;
    const selection = window.getSelection();
    if (!selection || selection.isCollapsed || !selection.rangeCount) {
      hideSelectionActions();
      return;
    }
    const range = selection.getRangeAt(0);
    if (!root.contains(range.startContainer) || !root.contains(range.endContainer)) {
      hideSelectionActions();
      return;
    }
    const elementFor = node => node instanceof Element ? node : node.parentElement;
    const startElement = elementFor(range.startContainer);
    const endElement = elementFor(range.endContainer);
    const startLayer = startElement?.closest('.farast-pdf-text-layer,.farast-pdf-cont-text,[data-reader-text-layer]');
    const endLayer = endElement?.closest('.farast-pdf-text-layer,.farast-pdf-cont-text,[data-reader-text-layer]');
    const startPage = startElement?.closest('.farast-reader-page-item');
    const endPage = endElement?.closest('.farast-reader-page-item');
    if (!startLayer || startLayer !== endLayer || !startPage || startPage !== endPage) {
      hideSelectionActions();
      return;
    }
    const text = range.toString().trim();
    const rect = range.getBoundingClientRect();
    if (text.length < 2 || !rect.width || !rect.height) {
      hideSelectionActions();
      return;
    }
    selectedRange = range.cloneRange();
    selectedLayer = startLayer;
    selectedText = range.toString();
    selectionActions.hidden = false;
    const bar = selectionActions.getBoundingClientRect();
    const width = document.documentElement.clientWidth || window.innerWidth;
    const left = Math.max(8, Math.min(width - bar.width - 8, rect.left + rect.width / 2 - bar.width / 2));
    const above = rect.top - bar.height - 10;
    const top = above >= 8 ? above : Math.min(window.innerHeight - bar.height - 8, rect.bottom + 10);
    selectionActions.style.left = Math.round(left) + 'px';
    selectionActions.style.top = Math.round(Math.max(8, top)) + 'px';
  };
  const scheduleSelectionActions = () => {
    if (selectionFrame) return;
    selectionFrame = requestAnimationFrame(updateSelectionActions);
  };
  selectionActions.addEventListener('mousedown', event => event.preventDefault());
  selectionActions.addEventListener('click', async event => {
    const button = event.target.closest('[data-reader-selection-action]');
    if (!button || !selectedRange) return;
    const action = button.dataset.readerSelectionAction;
    const range = selectedRange.cloneRange();
    const layer = selectedLayer;
    const quote = selectedText;
    hideSelectionActions();
    try {
      await ensurePreferences();
      if (window.FarastReaderPersonalToolsReady) await window.FarastReaderPersonalToolsReady;
      let restoredRange = range;
      if (!range.startContainer.isConnected || !range.endContainer.isConnected || range.toString() !== quote) {
        if (!layer?.isConnected) throw new Error('متن انتخاب‌شده پس از آماده‌سازی ابزارها دیگر در دسترس نیست.');
        const walker = document.createTreeWalker(layer, NodeFilter.SHOW_TEXT);
        const nodes = [];
        let fullText = '';
        while (walker.nextNode()) {
          nodes.push({ node: walker.currentNode, start: fullText.length });
          fullText += walker.currentNode.nodeValue || '';
        }
        const start = fullText.indexOf(quote);
        if (start < 0) throw new Error('متن انتخاب‌شده در صفحه پیدا نشد.');
        const end = start + quote.length;
        const startNode = [...nodes].reverse().find(item => item.start <= start);
        const endNode = [...nodes].reverse().find(item => item.start < end);
        if (!startNode || !endNode) throw new Error('محدوده متن انتخاب‌شده قابل بازیابی نیست.');
        restoredRange = document.createRange();
        restoredRange.setStart(startNode.node, start - startNode.start);
        restoredRange.setEnd(endNode.node, end - endNode.start);
      }
      const selection = window.getSelection();
      selection?.removeAllRanges();
      selection?.addRange(restoredRange);
      const target = root.querySelector(action === 'highlight' ? '[data-reader-highlight]' : '[data-reader-note]');
      if (!target) throw new Error('ابزار مربوط به متن انتخاب‌شده در دسترس نیست.');
      target.click();
    } catch (error) {
      console.error('[FARAST Reader selection action]', error);
      setStatus(error?.message || 'اجرای عملیات روی متن انتخاب‌شده ناموفق بود.');
    }
  });
  document.addEventListener('selectionchange', scheduleSelectionActions);
  window.addEventListener('scroll', scheduleSelectionActions, true);
  window.addEventListener('resize', scheduleSelectionActions);

  let activeTab = 'study';
  const activate = async key => {
    if (!panelFor.has(key)) return;
    activeTab = key;
    for (const button of nav.querySelectorAll('[data-reader-hub-tab]')) {
      const selected = button.dataset.readerHubTab === key;
      button.setAttribute('aria-selected', String(selected));
      button.tabIndex = selected ? 0 : -1;
      button.classList.toggle('is-active', selected);
    }
    for (const [name, panel] of panelFor) panel.hidden = name !== key;
    placeOwnedPanels();
    setStatus('', false);

    try {
      if (key === 'annotate') {
        setStatus('در حال آماده‌سازی ابزارهای حاشیه‌نویسی…');
        await ensureAnnotations();
      } else if (key === 'preferences') {
        setStatus('در حال آماده‌سازی تنظیمات…');
        await ensurePreferences();
      } else if (key === 'audio') {
        setStatus('در حال بررسی نسخه صوتی…');
        await ensureAudio();
      } else if (key === 'discussion') {
        setStatus('در حال آماده‌سازی گفت‌وگوهای سند…');
        await ensureDiscussions();
        const target = root.querySelector('#reader-discussions');
        if (target) {
          discussionPanel.replaceChildren();
          const note = document.createElement('p');
          note.className = 'farast-reader-hub-empty';
          note.textContent = 'گفت‌وگوها به بخش پایینی سند منتقل شده‌اند.';
          const jump = document.createElement('button');
          jump.type = 'button';
          jump.className = 'reader-tool reader-tool-wide';
          jump.textContent = 'رفتن به گفت‌وگوهای سند';
          jump.addEventListener('click', () => target.scrollIntoView({ behavior: 'smooth', block: 'start' }));
          discussionPanel.append(note, jump);
        } else {
          discussionPanel.textContent = 'بخش گفت‌وگو برای این سند در دسترس نیست.';
        }
      }
      if (key !== 'study') setStatus('', false);
    } catch (error) {
      console.error('[FARAST Reader workspace]', error);
      setStatus(error?.message || 'بارگذاری این بخش ناموفق بود. دوباره تلاش کنید.');
      const retry = document.createElement('button');
      retry.type = 'button';
      retry.className = 'reader-tool reader-tool-wide';
      retry.textContent = 'تلاش دوباره';
      retry.addEventListener('click', () => activate(key));
      panelFor.get(key).append(retry);
    }
  };

  tabLabels.forEach(([key, label, icon]) => {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'farast-reader-hub-tab';
    button.dataset.readerHubTab = key;
    button.id = 'reader-hub-tab-' + key;
    button.setAttribute('role', 'tab');
    button.setAttribute('aria-controls', 'reader-hub-panel-' + key);
    button.setAttribute('aria-selected', String(key === activeTab));
    button.tabIndex = key === activeTab ? 0 : -1;
    button.innerHTML = '<i class="fa-solid ' + icon + '" aria-hidden="true"></i><span></span>';
    button.querySelector('span').textContent = label;
    button.addEventListener('click', () => activate(key));
    nav.append(button);
  });

  nav.addEventListener('keydown', event => {
    const tabs = [...nav.querySelectorAll('[role="tab"]')];
    const current = tabs.indexOf(document.activeElement);
    if (current < 0) return;
    let next = current;
    if (event.key === 'ArrowLeft') next = Math.min(tabs.length - 1, current + 1);
    else if (event.key === 'ArrowRight') next = Math.max(0, current - 1);
    else if (event.key === 'Home') next = 0;
    else if (event.key === 'End') next = tabs.length - 1;
    else return;
    event.preventDefault();
    tabs[next].focus();
    activate(tabs[next].dataset.readerHubTab);
  });

  hub.append(nav, panels, status);
  toolbar.after(hub);

  const observer = new MutationObserver(() => placeOwnedPanels());
  observer.observe(root, { childList: true, subtree: true });
  root.addEventListener('farast:reader-audio-state', placeOwnedPanels);

  const discussionSection = root.querySelector('#reader-discussions');
  let discussionObserver = null;
  const loadDiscussionOnVisibility = () => {
    if (!discussionSection) return;
    const bounds = discussionSection.getBoundingClientRect();
    if (bounds.top > window.innerHeight + 400 || bounds.bottom < -400) return;
    ensureDiscussions().catch(error => {
      console.error('[FARAST Reader discussions]', error);
      setStatus('بارگذاری گفت‌وگوها ناموفق بود.');
    });
    discussionObserver?.disconnect();
    discussionObserver = null;
    window.removeEventListener('scroll', loadDiscussionOnVisibility);
    window.removeEventListener('resize', loadDiscussionOnVisibility);
  };
  if (discussionSection && 'IntersectionObserver' in window) {
    discussionObserver = new IntersectionObserver(entries => {
      if (entries.some(entry => entry.isIntersecting)) loadDiscussionOnVisibility();
    }, { rootMargin: '400px 0px' });
    discussionObserver.observe(discussionSection);
  } else if (discussionSection) {
    window.addEventListener('scroll', loadDiscussionOnVisibility, { passive: true });
    window.addEventListener('resize', loadDiscussionOnVisibility, { passive: true });
    loadDiscussionOnVisibility();
  }

  document.addEventListener('keydown', event => {
    if ((!root.contains(event.target) && event.target !== document.body && event.target !== document.documentElement) || event.ctrlKey || event.metaKey || event.altKey) return;
    if (event.key !== '?' && !(event.code === 'Slash' && event.shiftKey)) return;
    if (event.target instanceof Element && event.target.closest('input,textarea,select,[contenteditable="true"],.farast-pdf-text-layer,.farast-pdf-cont-text,[data-reader-text-layer]')) return;
    if (ready.has('/js/farast-reader-help.js?v=20261212workspace1')) return;
    event.preventDefault();
    openHelp().catch(error => {
      console.error('[FARAST Reader help]', error);
      setStatus('بارگذاری راهنمای میان‌برها ناموفق بود.');
    });
  }, true);

  const ensureDocumentText = () => {
    if (root.dataset.readerMode === 'document' && root.querySelector('[data-reader-page]')) {
      loadModule('/js/farast-reader-document.js?v=20261212workspace1').catch(error => {
        console.error('[FARAST Reader document]', error);
        setStatus('بارگذاری محتوای متنی سند ناموفق بود.');
      });
    }
  };
  ensureDocumentText();

  if (['pending', 'upgrading', 'failed', 'unavailable'].includes(root.dataset.readerAudioStatus)) {
    loadModule('/js/farast-reader-document-audio.js?v=20261212workspace1').catch(error => {
      console.error('[FARAST Reader audio readiness]', error);
      setStatus('بررسی وضعیت آماده‌سازی صوت ناموفق بود.');
    });
  }

  const storage = window.FarastReaderDurableStore;
  if (storage) {
    const product = String(root.dataset.productId || location.pathname);
    const restore = key => storage.restore(key).catch(() => null);
    const schedule = window.requestIdleCallback || (callback => window.setTimeout(callback, 1200));
    schedule(async () => {
      const [annotations, ink, preferences] = await Promise.all([
        restore('farast-reader:annotations:v1:' + product),
        restore('farast-reader:pressure-ink:v1:' + product),
        restore('farast.reader.personal-tools.v1:' + product)
      ]);
      if (annotations || ink) {
        try { await ensureAnnotations(); } catch (error) { console.error(error); }
      }
      if (preferences) {
        try { await ensurePreferences(); } catch (error) { console.error(error); }
      }
      placeOwnedPanels();
    });
  }

  window.addEventListener('pagehide', () => {
    observer.disconnect();
    discussionObserver?.disconnect();
    if (selectionFrame) cancelAnimationFrame(selectionFrame);
    selectionActions.remove();
    document.removeEventListener('selectionchange', scheduleSelectionActions);
    window.removeEventListener('scroll', scheduleSelectionActions, true);
    window.removeEventListener('resize', scheduleSelectionActions);
  }, { once: true });
})();
