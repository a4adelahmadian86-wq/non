(()=> {
  'use strict';
  const root=document.querySelector('[data-reader-root]');
  if(!root)return;

  // Make storage limitations visible instead of silently losing device-local changes.
  const storageWarning=document.createElement('div');
  storageWarning.className='farast-reader-storage-warning';
  storageWarning.hidden=true;
  storageWarning.setAttribute('role','status');
  storageWarning.setAttribute('aria-live','polite');
  storageWarning.style.cssText='flex-basis:100%;padding:8px 12px;border:1px solid rgba(234,88,12,.28);border-radius:8px;background:#fff7ed;color:#9a3412;font-size:.75rem;line-height:1.7';
  const storageToolbar=root.querySelector('.farast-reader-toolbar');
  (storageToolbar||root).prepend(storageWarning);
  const remoteSyncWarning=document.createElement('div');
  remoteSyncWarning.className='farast-reader-remote-sync-warning';
  remoteSyncWarning.hidden=true;
  remoteSyncWarning.setAttribute('role','status');
  remoteSyncWarning.setAttribute('aria-live','polite');
  remoteSyncWarning.style.cssText=storageWarning.style.cssText;
  remoteSyncWarning.textContent='همگام‌سازی پیشرفت مطالعه با حساب کاربری ناموفق بود؛ اطلاعات این دستگاه حفظ شده‌اند و اتصال را بررسی کنید.';
  (storageToolbar||root).prepend(remoteSyncWarning);
  window.addEventListener('farast:reader-remote-sync-error',()=>{remoteSyncWarning.hidden=false;});
  window.addEventListener('farast:reader-remote-sync-success',()=>{remoteSyncWarning.hidden=true;});
  let storageWriteFailed=false,storagePersistenceUnavailable=false;
  window.addEventListener('farast:storage-persistence-status',event=>{
    if(event.detail?.persisted===true){storagePersistenceUnavailable=false;if(!storageWriteFailed)storageWarning.hidden=true;return;}
    if(event.detail?.persisted!==true){
      storagePersistenceUnavailable=true;
      storageWarning.textContent='ذخیره‌سازی پایدار مرورگر فعال نشده است. اطلاعات در IndexedDB نگه‌داری می‌شوند، اما ممکن است در پاک‌سازی داده‌های سایت یا کمبود فضای دستگاه حذف شوند.';
      storageWarning.hidden=false;
    }
  });
  window.addEventListener('farast:storage-database-ready',()=>{
    if(storageWriteFailed)return;
    if(storagePersistenceUnavailable){
      storageWarning.textContent='ذخیره‌سازی پایدار مرورگر فعال نشده است. اطلاعات در IndexedDB نگه‌داری می‌شوند، اما ممکن است در پاک‌سازی داده‌های سایت یا کمبود فضای دستگاه حذف شوند.';
      storageWarning.hidden=false;
      return;
    }
    storageWarning.hidden=true;
  });
  window.addEventListener('farast:storage-blocked',()=>{
    storageWarning.textContent='حافظهٔ خوانشگر در تب دیگری در حال به‌روزرسانی است؛ پس از بسته‌شدن تب قدیمی، ذخیره‌سازی دوباره متصل می‌شود.';
    storageWarning.hidden=false;
  });
  window.addEventListener('farast:storage-read-error',()=>{
    storageWriteFailed=true;
    storageWarning.textContent='خواندن اطلاعات از حافظه پایدار دستگاه ناموفق شد؛ ممکن است وضعیت قبلی مطالعه یا یادداشت‌ها در دسترس نباشد. فضای دستگاه و مجوزهای مرورگر را بررسی کنید.';
    storageWarning.hidden=false;
  });
  window.addEventListener('farast:storage-write-error',()=>{
    storageWriteFailed=true;
    storageWarning.textContent='ذخیره‌سازی در IndexedDB ناموفق شد؛ تغییرات جدید ممکن است پایدار نشده باشند. فضای آزاد و مجوزهای مرورگر را بررسی کنید.';
    storageWarning.hidden=false;
  });

  const articles=[...root.querySelectorAll('.farast-reader-page-item')];
  const thumbsHost=root.querySelector('.farast-reader-thumbs');
  const pageInput=root.querySelector('#reader-page-number');
  const pageTotal=root.querySelector('.reader-page-input span:last-child');
  const zoomLabel=root.querySelector('#reader-zoom-label');
  const zoomPresetSelect=root.querySelector('#reader-zoom-presets');
  const progress=root.querySelector('#reader-progress');
  const progressBar=root.querySelector('.farast-reader-progress');
  const stage=root.querySelector('#reader-stage');
  const searchInput=root.querySelector('#reader-search-input');
  const searchCount=root.querySelector('#reader-search-count');
  let pdfCanvas=null,pdfSurface=null,pdfLoading=null,continuousHost=null;
  const scrollModeButton=root.querySelector('#reader-scroll-mode');
  const searchGroup=root.querySelector('.reader-search-group');
  searchCount?.setAttribute('aria-live','polite');
  searchCount?.setAttribute('aria-atomic','true');
  searchGroup?.setAttribute('aria-busy','false');
  const rotateButton=root.querySelector('#reader-rotate');
  const outlineSection=root.querySelector('#reader-outline');
  const outlineHost=root.querySelector('#reader-outline-list');
  const layersSection=root.querySelector('#reader-layers');
  const layersHost=root.querySelector('#reader-layers-list');
  const sidebarTabList=root.querySelector('.farast-reader-sidebar-tabs');
  const sidebarTabButtons=[...root.querySelectorAll('[data-reader-sidebar-tab]')];
  const sidebarPanels={
    pages:root.querySelector('#reader-thumbs-panel'),
    outline:outlineSection,
    layers:layersSection
  };
  let activeSidebarTab='pages';
  const isSidebarTabAvailable=name=>name==='pages'||sidebarPanels[name]?.dataset.readerSidebarAvailable==='true';
  const syncSidebarTabs=()=>{
    if(!sidebarTabList||!sidebarTabButtons.length)return;
    if(!isSidebarTabAvailable(activeSidebarTab))activeSidebarTab='pages';
    sidebarTabButtons.forEach(button=>{
      const name=button.dataset.readerSidebarTab;
      const available=isSidebarTabAvailable(name);
      const selected=available&&name===activeSidebarTab;
      button.hidden=!available;
      button.setAttribute('aria-selected',selected?'true':'false');
      button.tabIndex=selected?0:-1;
      const panel=sidebarPanels[name];
      if(panel)panel.hidden=!available||!selected;
    });
  };
  const setSidebarTabAvailability=(name,available)=>{
    const panel=sidebarPanels[name];
    if(!panel)return;
    panel.dataset.readerSidebarAvailable=available?'true':'false';
    if(!sidebarTabList||!sidebarTabButtons.length){
      panel.hidden=!available;
      return;
    }
    syncSidebarTabs();
  };
  const activateSidebarTab=(name,focus=false)=>{
    if(!sidebarPanels[name]||!isSidebarTabAvailable(name))return;
    activeSidebarTab=name;
    syncSidebarTabs();
    if(focus)sidebarTabButtons.find(button=>button.dataset.readerSidebarTab===name)?.focus();
  };
  if(sidebarTabList){
    sidebarTabButtons.forEach(button=>button.addEventListener('click',()=>activateSidebarTab(button.dataset.readerSidebarTab)));
    sidebarTabList.addEventListener('keydown',event=>{
      if(!['ArrowLeft','ArrowRight','Home','End'].includes(event.key))return;
      const available=sidebarTabButtons.filter(button=>!button.hidden);
      if(!available.length)return;
      const current=Math.max(0,available.findIndex(button=>button.dataset.readerSidebarTab===activeSidebarTab));
      let next=current;
      if(event.key==='Home')next=0;
      else if(event.key==='End')next=available.length-1;
      else{
        const rtl=getComputedStyle(sidebarTabList).direction==='rtl';
        const forward=rtl?event.key==='ArrowLeft':event.key==='ArrowRight';
        next=(current+(forward?1:-1)+available.length)%available.length;
      }
      event.preventDefault();
      activateSidebarTab(available[next].dataset.readerSidebarTab,true);
    });
    syncSidebarTabs();
  }

  let pdfjsPromise=null;
  const getPdfjs=()=>{
    if(root.dataset.readerPdfEngine==='missing')return Promise.reject(new Error('PDF_ENGINE_MISSING'));
    if(window.pdfjsLib)return Promise.resolve(window.pdfjsLib);
    if(!pdfjsPromise){
      pdfjsPromise=import('/vendor/pdfjs/legacy/build/pdf.mjs')
        .then(module=>{window.pdfjsLib=module;return module;})
        .catch(error=>{pdfjsPromise=null;if(error&&typeof error==='object')error.farastPdfEngineUnavailable=true;throw error;});
    }
    return pdfjsPromise;
  };
  let pdfViewerPromise=null,pdfLinkService=null,pdfLinkEventBus=null,pdfLinkDocument=null;
  const getPdfViewer=()=>{
    if(!pdfViewerPromise){
      pdfViewerPromise=import('/vendor/pdfjs/legacy/web/pdf_viewer.mjs')
        .catch(error=>{pdfViewerPromise=null;throw error;});
    }
    return pdfViewerPromise;
  };
  const getPdfLinkService=async()=>{
    if(!pdfDoc)throw new Error('PDF document is not ready');
    if(pdfLinkDocument===pdfDoc&&pdfLinkService)return pdfLinkService;
    const viewer=await getPdfViewer();
    const eventBus=new viewer.EventBus();
    const service=new viewer.PDFLinkService({
      eventBus,
      externalLinkEnabled:true,
      externalLinkTarget:2,
      externalLinkRel:'noopener noreferrer nofollow'
    });
    service.setDocument(pdfDoc);
    service.setViewer({
      get pagesCount(){return pdfDoc?.numPages||0;},
      scrollPageIntoView:({pageNumber})=>{navigatePdfPage(pageNumber).catch(showPdfError);}
    });
    eventBus.on('namedaction',({action})=>{
      if(action==='NextPage')navigatePdfPage(pdfPage+1).catch(showPdfError);
      else if(action==='PrevPage')navigatePdfPage(pdfPage-1).catch(showPdfError);
      else if(action==='FirstPage')navigatePdfPage(1).catch(showPdfError);
      else if(action==='LastPage')navigatePdfPage(pdfDoc.numPages).catch(showPdfError);
    });
    service.executeSetOCGState=async action=>{
      if(!pdfOptionalContentConfig?.setOCGState)return;
      pdfOptionalContentConfig.setOCGState(action);
      refreshPdfLayerControls();
      if(continuousMode)await refreshContinuousVisiblePages(true);
      else await renderPdfPage(pdfPage);
    };
    pdfLinkService=service;pdfLinkEventBus=eventBus;pdfLinkDocument=pdfDoc;
    return service;
  };
  const renderPdfAnnotationLayer=async(page,viewport,container,isCurrent=()=>true)=>{
    if(!container||!pdfDoc||!window.pdfjsLib?.AnnotationLayer)return;
    const annotations=await page.getAnnotations({intent:'display'});
    if(!isCurrent())return;
    const linkService=await getPdfLinkService();
    if(!isCurrent())return;
    const layerViewport=viewport.clone({dontFlip:true});
    container.replaceChildren();
    container.style.width=viewport.width+'px';
    container.style.height=viewport.height+'px';
    const layer=new window.pdfjsLib.AnnotationLayer({
      accessibilityManager:null,
      annotationCanvasMap:null,
      annotationEditorUIManager:null,
      annotationStorage:pdfDoc.annotationStorage,
      div:container,
      linkService,
      page,
      structTreeLayer:null,
      viewport:layerViewport
    });
    await layer.render({
      annotations,
      div:container,
      imageResourcesPath:'/vendor/pdfjs/legacy/web/images/',
      linkService,
      page,
      renderForms:true,
      viewport:layerViewport
    });
    if(!isCurrent())container.replaceChildren();
  };


  let itemIndex=0,zoom=1,rotation=0,pdfDoc=null,pdfOptionalContentConfig=null,pdfPage=1,pdfMatches=[],matchIndex=-1,searchTotalMatches=0,renderTask=null,pdfRenderSequence=0,continuousMode=false,continuousObserver=null,continuousFallbackHandler=null,continuousFallbackFrame=0,activePdfUrl=null,searchRequest=0;
  let continuousNavigationTarget=null,continuousNavigationSequence=0,readerNavigationRevision=0,continuousRenderGeneration=0,pdfLoadGeneration=0,pdfLoadingTask=null,pdfLoadingUrl=null,pdfLoadPromise=null,pdfLoadPromiseUrl=null;
  const clamp=(n,min,max)=>Math.min(max,Math.max(min,n));
  const activeArticle=()=>articles[itemIndex];
  const isPdf=()=>Boolean(activeArticle()?.querySelector('.farast-pdf-document'));
  const faNumber=n=>Number(n).toLocaleString('fa-IR');

  const normalizePdfSearchText=value=>String(value??'')
    .normalize('NFKC')
    .replace(/[\u200c-\u200f\u202a-\u202e\u00ad]/g,'')
    .replace(/[\u064b-\u065f\u0670]/g,'')
    .replace(/[يى]/g,'ی')
    .replace(/ك/g,'ک')
    .replace(/\s+/g,' ')
    .trim()
    .toLocaleLowerCase();
  const countPdfSearchMatches=(text,query)=>{
    if(!query)return 0;
    let count=0,index=0;
    while((index=text.indexOf(query,index))!==-1){count++;index+=query.length;}
    return count;
  };

  const productKey=String(root.dataset.productId||location.pathname);
  const storageKey='farast-reader:v1:'+productKey;
  const resumeButton=root.querySelector('#reader-resume');
  const bookmarkButton=root.querySelector('#reader-bookmark-toggle');
  const bookmarksOpenButton=root.querySelector('#reader-bookmarks-open');
  const bookmarksPanel=root.querySelector('#reader-bookmarks-panel');
  let restoringInitial=true,readerStateRevision=0;
  let readerState={progress:null,bookmarks:[]};
  try{
    const stored=JSON.parse(localStorage.getItem(storageKey)||'null');
    if(stored&&typeof stored==='object'){
      const saved=stored.progress;
      const bookmarks=Array.isArray(stored.bookmarks)?stored.bookmarks:[];
      readerState={
        progress:saved&&Number.isInteger(saved.section)&&Number.isInteger(saved.page)&&saved.section>=0&&saved.section<articles.length&&saved.page>0?saved:null,
        bookmarks:bookmarks.filter(item=>item&&Number.isInteger(item.section)&&Number.isInteger(item.page)&&item.section>=0&&item.section<articles.length&&item.page>0).slice(0,100)
      };
    }
  }catch(_){readerState={progress:null,bookmarks:[]};}

  const currentPosition=()=>({section:itemIndex,page:isPdf()?pdfPage:1});
  const samePosition=(a,b)=>Boolean(a&&b&&a.section===b.section&&a.page===b.page);
  const persistReaderState=()=>{
    readerStateRevision++;
    const raw=JSON.stringify(readerState);try{localStorage.setItem(storageKey,raw);}catch(_){}window.FarastReaderDurableStore?.set(storageKey,raw).catch(()=>{});
  };
  const restoreDurableReaderState=async()=>{
    if(!window.FarastReaderDurableStore)return;
    const revisionAtRestoreStart=readerStateRevision;
    try{
      let legacy=null;try{legacy=localStorage.getItem(storageKey);}catch(_){}
      const raw=await window.FarastReaderDurableStore.migrate(storageKey,legacy);
      // A user action made while IndexedDB was opening is newer than this snapshot.
      if(raw&&readerStateRevision===revisionAtRestoreStart){
        const stored=JSON.parse(raw);
        if(stored&&typeof stored==='object'){
          const saved=stored.progress,bookmarks=Array.isArray(stored.bookmarks)?stored.bookmarks:[];
          readerState={progress:saved&&Number.isInteger(saved.section)&&Number.isInteger(saved.page)&&saved.section>=0&&saved.section<articles.length&&saved.page>0?saved:null,bookmarks:bookmarks.filter(item=>item&&Number.isInteger(item.section)&&Number.isInteger(item.page)&&item.section>=0&&item.section<articles.length&&item.page>0).slice(0,100)};
        }
      }
      await window.FarastReaderDurableStore.requestPersistence();
    }catch(_){}
  };
  const remoteStateUrl=root.dataset.readerStateUrl||'';
  let remoteSyncTimer=null,remoteSyncInFlight=Promise.resolve();
  const queueRemoteSync=()=>{
    if(!remoteStateUrl)return;
    if(remoteSyncTimer)clearTimeout(remoteSyncTimer);
    remoteSyncTimer=setTimeout(()=>{
      const csrf=document.querySelector('meta[name="csrf-token"]')?.content||'';
      const body=JSON.stringify({progress:readerState.progress,bookmarks:readerState.bookmarks});
      // Keep writes ordered: a slower older PUT must never finish after and overwrite a newer snapshot.
      remoteSyncInFlight=remoteSyncInFlight.catch(()=>{}).then(()=>fetch(remoteStateUrl,{
        method:'PUT',
        credentials:'same-origin',
        headers:{'Accept':'application/json','Content-Type':'application/json','X-CSRF-TOKEN':csrf,'X-Requested-With':'XMLHttpRequest'},
        body
      })).then(response=>{
        if(!response.ok)throw new Error('Reader state sync failed with HTTP '+response.status);
        window.dispatchEvent(new Event('farast:reader-remote-sync-success'));
      }).catch(error=>{
        window.dispatchEvent(new CustomEvent('farast:reader-remote-sync-error',{detail:{name:error?.name||'SyncError'}}));
      });
    },650);
  };
  const loadRemoteReaderState=async()=>{
    if(!remoteStateUrl)return;
    const revisionAtRequest=readerStateRevision;
    try{
      const response=await fetch(remoteStateUrl,{credentials:'same-origin',headers:{'Accept':'application/json'}});
      if(!response.ok)return;
      const remote=await response.json();
      if(readerStateRevision!==revisionAtRequest){queueRemoteSync();return;}
      const hasLocalState=Boolean(readerState.progress||readerState.bookmarks.length);
      if(remote.updated_at&&!hasLocalState){
        const saved=remote.progress;
        readerState.progress=saved&&Number.isInteger(saved.section)&&Number.isInteger(saved.page)&&saved.section>=0&&saved.section<articles.length&&saved.page>0?saved:null;
        readerState.bookmarks=(Array.isArray(remote.bookmarks)?remote.bookmarks:[])
          .filter(item=>item&&Number.isInteger(item.section)&&Number.isInteger(item.page)&&item.section>=0&&item.section<articles.length&&item.page>0).slice(0,100);
      }else if(hasLocalState){
        // Device-local IndexedDB state is canonical; remote state is only a fallback for a new device.
        queueRemoteSync();
      }
      persistReaderState();
      renderBookmarks();
      refreshResumeButton();
      refreshBookmarkButton();
    }catch(_){}
  };
  const refreshResumeButton=()=>{
    if(!resumeButton)return;
    const saved=readerState.progress;
    const current=currentPosition();
    const available=saved&&!samePosition(saved,current);
    resumeButton.hidden=!available;
    if(available){
      const label='ادامه از بخش '+faNumber(saved.section+1)+(saved.page>1?' · صفحه '+faNumber(saved.page):'');
      resumeButton.title=label;
      resumeButton.setAttribute('aria-label',label);
      resumeButton.querySelector('span')?.replaceChildren(document.createTextNode(label));
    }
  };
  const saveReaderProgress=()=>{
    if(restoringInitial)return;
    const current=currentPosition();
    if(samePosition(readerState.progress,current))return;
    readerState.progress=current;
    persistReaderState();
    refreshResumeButton();
    queueRemoteSync();
  };
  const isCurrentBookmarked=()=>readerState.bookmarks.some(item=>samePosition(item,currentPosition()));
  const refreshBookmarkButton=()=>{
    if(!bookmarkButton)return;
    const active=isCurrentBookmarked();
    bookmarkButton.setAttribute('aria-pressed',String(active));
    bookmarkButton.title=active?'حذف نشانک این صفحه':'ثبت نشانک این صفحه';
    bookmarkButton.setAttribute('aria-label',bookmarkButton.title);
    const icon=bookmarkButton.querySelector('i');
    if(icon){icon.classList.toggle('fa-solid',active);icon.classList.toggle('fa-regular',!active);}
  };
  const renderBookmarks=()=>{
    if(!bookmarksPanel)return;
    bookmarksPanel.replaceChildren();
    if(!readerState.bookmarks.length){
      const empty=document.createElement('span');
      empty.className='farast-reader-bookmarks-empty';
      empty.textContent='هنوز نشانکی ذخیره نشده است.';
      bookmarksPanel.append(empty);
      return;
    }
    readerState.bookmarks.forEach((bookmark,index)=>{
      const item=document.createElement('div');
      item.className='farast-reader-bookmark-item';
      const go=document.createElement('button');
      go.type='button';
      go.textContent='بخش '+faNumber(bookmark.section+1)+(bookmark.page>1?' · صفحه '+faNumber(bookmark.page):'');
      go.addEventListener('click',async()=>{
        try{
          await showItem(bookmark.section);
          if(isPdf()&&pdfDoc)await navigatePdfPage(bookmark.page);
          bookmarksPanel.hidden=true;
          bookmarksOpenButton?.setAttribute('aria-expanded','false');
        }catch(error){showPdfError(error);}
      });
      const remove=document.createElement('button');
      remove.type='button';
      remove.className='farast-reader-bookmark-remove';
      remove.setAttribute('aria-label','حذف نشانک '+(index+1));
      remove.textContent='×';
      remove.addEventListener('click',()=>{
        readerState.bookmarks.splice(index,1);
        persistReaderState();renderBookmarks();refreshBookmarkButton();queueRemoteSync();
      });
      item.append(go,remove);
      bookmarksPanel.append(item);
    });
  };

  const updateProgress=(current,total)=>{
    const percent=Math.round((current/Math.max(total,1))*100);
    if(progress)progress.style.width=percent+'%';
    if(progressBar)progressBar.setAttribute('aria-valuenow',String(percent));
  };

  const setPageControls=(current,total)=>{
    if(isPdf())activeArticle()?.setAttribute('data-pdf-page',String(current));
    if(pageInput){pageInput.max=String(total);pageInput.value=String(current);}
    if(pageTotal)pageTotal.textContent='/ '+faNumber(total);
    updateProgress(current,total);
    saveReaderProgress();
    refreshBookmarkButton();
    root.dispatchEvent(new CustomEvent('farast:reader-page-change', { detail: { page: Number(current) || 1 } }));
    root.querySelectorAll('.farast-reader-thumb[data-pdf-page]').forEach(thumb=>{
      const active=Number(thumb.dataset.pdfPage)===Number(current);
      thumb.classList.toggle('is-active',active);
      thumb.setAttribute('aria-current',active?'page':'false');
    });
  };

  const setZoomLabel=()=>{
    if(zoomLabel)zoomLabel.textContent=zoom===0?'تناسب عرض':zoom===-1?'تناسب صفحه':faNumber(Math.round(zoom*100))+'٪';
    if(zoomPresetSelect){
      const presetValue=zoom>0?String(Math.round(zoom*100)):'';
      zoomPresetSelect.value=[...zoomPresetSelect.options].some(option=>option.value===presetValue)?presetValue:'';
    }
  };

  // Paint the account mark into the rendered page bitmap, not only as removable HTML.
  const paintPdfWatermark=canvas=>{
    if(!canvas?.width||!canvas?.height||activeArticle()?.classList.contains('is-server-watermarked'))return;
    const identity=(root.querySelector('.farast-reader-account span')?.textContent||'حساب کاربر').trim();
    const context=canvas.getContext('2d');
    if(!context)return;
    const width=canvas.width,height=canvas.height;
    const label=identity+' · FARAST';
    const fontSize=Math.max(20,Math.min(34,Math.round(width/40)));
    context.save();
    context.setTransform(1,0,0,1,0,0);
    context.globalAlpha=.24;
    context.fillStyle='#26364b';
    context.font='700 '+fontSize+'px Tahoma, Arial, sans-serif';
    context.textAlign='center';
    const stepX=Math.max(260,Math.round(width/2.15));
    const stepY=Math.max(150,Math.round(height/4.2));
    for(let y=stepY/2;y<height+stepY;y+=stepY){
      for(let x=stepX/2;x<width+stepX;x+=stepX){
        context.save();
        context.translate(x,y);
        context.rotate(-Math.PI/7);
        context.fillText(label,0,0);
        context.restore();
      }
    }
    // Keep a clearly detectable, low-opacity identity mark in the lower half of the
    // rendered bitmap as well; this remains part of the page pixels, not removable HTML.
    context.save();
    context.setTransform(1,0,0,1,0,0);
    context.globalAlpha=.30;
    context.fillStyle='#64748b';
    context.font='700 '+Math.max(18,Math.min(28,Math.round(width/48)))+'px Tahoma, Arial, sans-serif';
    context.textAlign='center';
    context.textBaseline='middle';
    context.translate(width/2,height*.70);
    context.rotate(-Math.PI/7);
    context.fillText(label,0,0);
    context.restore();
    context.restore();
  };

  const renderPdfPage=async(number)=>{
    const renderDocument=pdfDoc;
    const canvas=pdfCanvas;
    const surface=pdfSurface;
    if(!renderDocument||!canvas)return;
    const isCurrent=()=>request===pdfRenderSequence&&renderDocument===pdfDoc&&canvas===pdfCanvas;
    const request=++pdfRenderSequence;
    const pageNumber=clamp(Number(number)||1,1,renderDocument.numPages);
    pdfPage=pageNumber;
    let page=null;
    try{
    if(renderTask){try{renderTask.cancel();}catch(_){}}
    page=await renderDocument.getPage(pageNumber);
    if(request!==pdfRenderSequence||renderDocument!==pdfDoc||canvas!==pdfCanvas)return;
    const base=page.getViewport({scale:1,rotation});
    const available=Math.max(280,(stage?.clientWidth||900)-64);
    const availableHeight=Math.max(280,(stage?.clientHeight||700)-80);
    const scale=zoom===0?Math.min(1.5,available/base.width):zoom===-1?Math.min(1.5,available/base.width,availableHeight/base.height):zoom;
    const viewport=page.getViewport({scale,rotation});
    const ratio=Math.min(window.devicePixelRatio||1,2);
    const context=canvas.getContext('2d',{alpha:false});
    if(!context){
      if(activateNativePdfFallback())return;
      throw new Error('PDF_CANVAS_CONTEXT_UNAVAILABLE');
    }
    canvas.width=Math.floor(viewport.width*ratio);
    canvas.height=Math.floor(viewport.height*ratio);
    canvas.style.width=viewport.width+'px';
    canvas.style.height=viewport.height+'px';
    if(surface){surface.style.width=viewport.width+'px';surface.style.minHeight=viewport.height+'px';}
    context.setTransform(ratio,0,0,ratio,0,0);
    const renderOptions={canvasContext:context,viewport};
    if(pdfOptionalContentConfig)renderOptions.optionalContentConfigPromise=Promise.resolve(pdfOptionalContentConfig);
    const activeRenderTask=page.render(renderOptions);
    renderTask=activeRenderTask;
    try{await activeRenderTask.promise;}catch(error){
      if(error?.name==='RenderingCancelledException'||error?.name==='AbortException')return;
      throw error;
    }finally{
      if(renderTask===activeRenderTask)renderTask=null;
    }
    if(request!==pdfRenderSequence||renderDocument!==pdfDoc||canvas!==pdfCanvas)return;
    paintPdfWatermark(canvas);

    const textLayer=activeArticle()?.querySelector('.farast-pdf-text-layer');
    if(textLayer&&window.pdfjsLib?.TextLayer){
      const textContent=await page.getTextContent();
      if(request!==pdfRenderSequence||renderDocument!==pdfDoc||canvas!==pdfCanvas)return;
      const stagingLayer=document.createElement('div');
      stagingLayer.className='textLayer';
      stagingLayer.style.width=viewport.width+'px';
      stagingLayer.style.height=viewport.height+'px';
      const layer=new window.pdfjsLib.TextLayer({textContentSource:textContent,container:stagingLayer,viewport});
      await layer.render();
      if(request!==pdfRenderSequence||renderDocument!==pdfDoc||canvas!==pdfCanvas)return;
      textLayer.replaceChildren(...stagingLayer.childNodes);
      textLayer.classList.add('textLayer');
      textLayer.style.pointerEvents='auto';textLayer.style.userSelect='text';textLayer.style.webkitUserSelect='text';
      textLayer.style.width=viewport.width+'px';
      textLayer.style.height=viewport.height+'px';
      const query=normalizePdfSearchText(searchInput?.value||'');
      textLayer.querySelectorAll('span').forEach(span=>{
        span.style.pointerEvents='auto';span.style.userSelect='text';span.style.webkitUserSelect='text';
        const spanText=normalizePdfSearchText(span.textContent);
        span.classList.toggle('reader-search-hit',Boolean(query)&&spanText.includes(query));
      });
    }
    const annotationLayer=activeArticle()?.querySelector('.farast-pdf-annotation-layer');
    if(annotationLayer)await renderPdfAnnotationLayer(page,viewport,annotationLayer,()=>request===pdfRenderSequence&&renderDocument===pdfDoc&&canvas===pdfCanvas);
    if(request!==pdfRenderSequence||renderDocument!==pdfDoc||canvas!==pdfCanvas)return;
    if(pdfLoading){pdfLoading.hidden=true;pdfLoading.style.display='none';}
    setPageControls(pageNumber,renderDocument.numPages);
    root.dispatchEvent(new CustomEvent('farast:reader-page-loaded',{detail:{page:pageNumber}}));
    }catch(error){
      if(!isCurrent()||error?.name==='RenderingCancelledException'||error?.name==='AbortException')return;
      showPdfError(error);
    }finally{
      try{page?.cleanup?.();}catch(_){}
    }
  };

  const releaseContinuousPage=wrapper=>{
    if(!wrapper)return;
    wrapper.dataset.keepRendered='0';
    if(wrapper.dataset.rendering==='1'){try{wrapper._renderTask?.cancel();}catch(_){}return;}
    wrapper.dataset.rendered='0';
    const canvas=wrapper.querySelector('canvas');
    if(canvas){canvas.width=0;canvas.height=0;canvas.style.width='';canvas.style.height='';}
    const text=wrapper.querySelector('.farast-pdf-cont-text');
    if(text){text.replaceChildren();text.style.width='';text.style.height='';}
    const annotations=wrapper.querySelector('.farast-pdf-annotation-layer');
    if(annotations)annotations.replaceChildren();
    // Release PDF.js page-level operator/image caches as well as the DOM canvas.
    const page=wrapper._pdfPage;
    if(page&&typeof page.cleanup==='function'){
      try{page.cleanup();}catch(_){}
    }
    wrapper._pdfPage=null;
    // Preserve the measured page box so off-screen pages remain scrollable placeholders.
    const width=Number(wrapper.dataset.renderedWidth)||0;
    const height=Number(wrapper.dataset.renderedHeight)||0;
    wrapper.style.width=width>0?width+'px':'';
    wrapper.style.minHeight=height>0?height+'px':'';
    root.dispatchEvent(new CustomEvent('farast:reader-page-released',{detail:{page:Number(wrapper.dataset.pdfContPage)||0,wrapper}}));
  };
  const releaseAllContinuousPages=()=>{
    if(!continuousHost)return;
    continuousHost.querySelectorAll('[data-pdf-cont-page]').forEach(releaseContinuousPage);
  };

  const clearContinuousFallback=()=>{
    if(continuousFallbackHandler&&stage)stage.removeEventListener('scroll',continuousFallbackHandler);
    continuousFallbackHandler=null;
    if(continuousFallbackFrame){cancelAnimationFrame(continuousFallbackFrame);continuousFallbackFrame=0;}
  };

  const renderContinuousPage=async(number)=>{
    if(!pdfDoc||!continuousHost)return;
    const renderDocument=pdfDoc;
    const renderHost=continuousHost;
    const renderGeneration=continuousRenderGeneration;
    const wrapper=continuousHost.querySelector('[data-pdf-cont-page="'+number+'"]');
    const canvas=wrapper?.querySelector('canvas');
    if(!wrapper||!canvas)return;
    wrapper.dataset.keepRendered='1';
    if(wrapper.dataset.rendered==='1'||wrapper.dataset.rendering==='1')return;
    wrapper.dataset.rendering='1';
    let page=null,renderSucceeded=false;
    try{
    page=await renderDocument.getPage(number);
    wrapper._pdfPage=page;
    // A document swap or continuous-mode rebuild invalidates this async render.
    if(renderGeneration!==continuousRenderGeneration||renderDocument!==pdfDoc||renderHost!==continuousHost||!renderHost.contains(wrapper)||wrapper.dataset.keepRendered!=='1')return;
    const base=page.getViewport({scale:1,rotation});
    const available=Math.max(280,(stage?.clientWidth||900)-64);
    const availableHeight=Math.max(280,(stage?.clientHeight||700)-80);
    const scale=zoom===0?Math.min(1.5,available/base.width):zoom===-1?Math.min(1.5,available/base.width,availableHeight/base.height):zoom;
    const viewport=page.getViewport({scale,rotation});
    const ratio=Math.min(window.devicePixelRatio||1,2);
    canvas.width=Math.floor(viewport.width*ratio);
    canvas.height=Math.floor(viewport.height*ratio);
    canvas.style.width=viewport.width+'px';
    canvas.style.height=viewport.height+'px';
    wrapper.style.width=viewport.width+'px';
    wrapper.style.minHeight=viewport.height+'px';
    wrapper.dataset.renderedWidth=String(Math.round(viewport.width));
    wrapper.dataset.renderedHeight=String(Math.round(viewport.height));
    const context=canvas.getContext('2d',{alpha:false});
    if(!context){
      if(activateNativePdfFallback())return;
      throw new Error('PDF_CANVAS_CONTEXT_UNAVAILABLE');
    }
    context.setTransform(ratio,0,0,ratio,0,0);
    const renderOptions={canvasContext:context,viewport};
    if(pdfOptionalContentConfig)renderOptions.optionalContentConfigPromise=Promise.resolve(pdfOptionalContentConfig);
    const renderTask=page.render(renderOptions);
    wrapper._renderTask=renderTask;
    await renderTask.promise;
    if(wrapper._renderTask===renderTask)wrapper._renderTask=null;
    if(renderGeneration!==continuousRenderGeneration||renderDocument!==pdfDoc||renderHost!==continuousHost||!renderHost.contains(wrapper)||wrapper.dataset.keepRendered!=='1')return;
    paintPdfWatermark(canvas);
    const textLayer=wrapper.querySelector('.farast-pdf-cont-text');
    if(textLayer&&window.pdfjsLib?.TextLayer){
      textLayer.innerHTML='';
      textLayer.style.width=viewport.width+'px';
      textLayer.style.height=viewport.height+'px';
      textLayer.style.pointerEvents='auto';textLayer.style.userSelect='text';textLayer.style.webkitUserSelect='text';
      const textContent=await page.getTextContent();
      if(renderGeneration!==continuousRenderGeneration||renderDocument!==pdfDoc||renderHost!==continuousHost||!renderHost.contains(wrapper)||wrapper.dataset.keepRendered!=='1')return;
      const layer=new window.pdfjsLib.TextLayer({textContentSource:textContent,container:textLayer,viewport});
      await layer.render();
      if(renderGeneration!==continuousRenderGeneration||renderDocument!==pdfDoc||renderHost!==continuousHost||!renderHost.contains(wrapper)||wrapper.dataset.keepRendered!=='1')return;
      const query=normalizePdfSearchText(searchInput?.value||'');
      textLayer.querySelectorAll('span').forEach(span=>{
        span.style.pointerEvents='auto';span.style.userSelect='text';span.style.webkitUserSelect='text';
        const spanText=normalizePdfSearchText(span.textContent);
        span.classList.toggle('reader-search-hit',Boolean(query)&&spanText.includes(query));
      });
    }
    const annotationLayer=wrapper.querySelector('.farast-pdf-annotation-layer');
    if(annotationLayer)await renderPdfAnnotationLayer(page,viewport,annotationLayer,()=>renderGeneration===continuousRenderGeneration&&renderDocument===pdfDoc&&renderHost===continuousHost&&renderHost.contains(wrapper)&&wrapper.dataset.keepRendered==='1'&&wrapper.dataset.rendering==='1');
    if(renderGeneration!==continuousRenderGeneration||renderDocument!==pdfDoc||renderHost!==continuousHost||!renderHost.contains(wrapper)||wrapper.dataset.keepRendered!=='1')return;
    wrapper.dataset.rendered='1';
    renderSucceeded=true;
    root.dispatchEvent(new CustomEvent('farast:reader-page-loaded',{detail:{page:number}}));
    }catch(error){
      if(error?.name==='RenderingCancelledException'||error?.name==='AbortException')return;
      throw error;
    }finally{
      wrapper._renderTask=null;
      if(!renderSucceeded){
        if(page){try{page.cleanup?.();}catch(_){}}
        if(wrapper._pdfPage===page)wrapper._pdfPage=null;
        if(wrapper.dataset.keepRendered==='1'){
          const failedCanvas=wrapper.querySelector('canvas');
          if(failedCanvas){failedCanvas.width=0;failedCanvas.height=0;failedCanvas.style.width='';failedCanvas.style.height='';}
          wrapper.querySelector('.farast-pdf-cont-text')?.replaceChildren();
          wrapper.querySelector('.farast-pdf-annotation-layer')?.replaceChildren();
          wrapper.dataset.rendered='0';
        }
      }
      const rerender=renderSucceeded&&wrapper.dataset.rerenderAfterRender==='1'&&wrapper.dataset.keepRendered==='1';
      delete wrapper.dataset.rerenderAfterRender;
      delete wrapper.dataset.rendering;
      if(wrapper.dataset.keepRendered==='0')releaseContinuousPage(wrapper);
      else if(rerender){
        wrapper.dataset.rendered='0';
        requestAnimationFrame(()=>renderContinuousPage(number).catch(showPdfError));
      }
    }
  };

  const updateContinuousPageFromViewport=()=>{
    if(!continuousMode||!stage||!continuousHost||!pdfDoc)return;
    // While an explicit page jump is being laid out, observer callbacks may still
    // describe the previous viewport. Keep the requested page authoritative.
    if(continuousNavigationTarget!==null){
      const target=continuousHost.querySelector('[data-pdf-cont-page="'+continuousNavigationTarget+'"]');
      if(target){pdfPage=continuousNavigationTarget;setPageControls(pdfPage,pdfDoc.numPages);}
      return continuousNavigationTarget;
    }
    const stageRect=stage.getBoundingClientRect();
    const stageCenter=(stageRect.top+stageRect.bottom)/2;
    let best=null;
    continuousHost.querySelectorAll('[data-pdf-cont-page]').forEach(node=>{
      const rect=node.getBoundingClientRect();
      const visibleHeight=Math.max(0,Math.min(rect.bottom,stageRect.bottom)-Math.max(rect.top,stageRect.top));
      if(visibleHeight<=0)return;
      const ratio=visibleHeight/Math.max(1,Math.min(rect.height,stageRect.height));
      const centerDistance=Math.abs((rect.top+rect.bottom)/2-stageCenter);
      if(!best||ratio>best.ratio+.001||(Math.abs(ratio-best.ratio)<=.001&&centerDistance<best.centerDistance)){
        best={number:Number(node.dataset.pdfContPage),ratio,centerDistance};
      }
    });
    if(best&&best.number!==pdfPage){
      pdfPage=best.number;
      setPageControls(best.number,pdfDoc.numPages);
    }
    return best?.number||pdfPage;
  };

  const buildContinuousPages=async()=>{
    if(!pdfDoc||!continuousHost)return;
    continuousHost.hidden=false;
    continuousObserver?.disconnect();
    continuousObserver=null;
    clearContinuousFallback();
    continuousRenderGeneration++;
    releaseAllContinuousPages();
    continuousHost.innerHTML='';
    const fragment=document.createDocumentFragment();
    for(let n=1;n<=pdfDoc.numPages;n++){
      const wrapper=document.createElement('section');
      wrapper.className='farast-pdf-cont-page';
      wrapper.dataset.pdfContPage=String(n);
      wrapper.dataset.rendered='0';
      wrapper.dataset.keepRendered='0';
      wrapper.setAttribute('aria-label','صفحه '+faNumber(n));
      const canvas=document.createElement('canvas');
      const textLayer=document.createElement('div');
      textLayer.className='farast-pdf-cont-text textLayer';
      const annotationLayer=document.createElement('div');
      annotationLayer.className='farast-pdf-annotation-layer annotationLayer';
      wrapper.append(canvas,textLayer,annotationLayer);
      fragment.append(wrapper);
    }
    continuousHost.append(fragment);
    if(pdfSurface){pdfSurface.classList.add('is-continuous');pdfSurface.style.width='100%';pdfSurface.style.minHeight='0';}
    if(window.IntersectionObserver){
      continuousObserver=new IntersectionObserver(entries=>{
        entries.forEach(entry=>{
          const number=Number(entry.target.dataset.pdfContPage);
          if(entry.isIntersecting){
            entry.target.dataset.keepRendered='1';
            renderContinuousPage(number).catch(showPdfError);
          }else{
            releaseContinuousPage(entry.target);
          }
        });
        // The observer's 650px root margin is for pre-rendering only. Select the
        // active page from the real stage viewport so nearby prefetched pages
        // cannot overwrite an explicit page-navigation request.
        updateContinuousPageFromViewport();
      },{root:stage,rootMargin:'650px 0px',threshold:[.05,.15,.35,.6]});
      continuousHost.querySelectorAll('[data-pdf-cont-page]').forEach(node=>continuousObserver.observe(node));
      // Render only pages near the viewport; off-screen canvases are released as they leave the window.
      renderContinuousPage(pdfPage).catch(showPdfError);
    }else{
      continuousFallbackHandler=()=>{
        if(continuousFallbackFrame)return;
        continuousFallbackFrame=requestAnimationFrame(()=>{
          continuousFallbackFrame=0;
          refreshContinuousVisiblePages(false).catch(showPdfError);
        });
      };
      stage?.addEventListener('scroll',continuousFallbackHandler,{passive:true});
      await refreshContinuousVisiblePages();
    }
  };

  const refreshContinuousVisiblePages=async(force=true)=>{
    if(!continuousMode||!stage||!continuousHost)return;
    const stageRect=stage.getBoundingClientRect();
    const nodes=[...continuousHost.querySelectorAll('[data-pdf-cont-page]')];
    const visible=nodes.filter(node=>{
      const rect=node.getBoundingClientRect();
      return rect.bottom>=stageRect.top-180&&rect.top<=stageRect.bottom+180;
    });
    const visibleSet=new Set(visible);
    const pending=[];
    nodes.forEach(node=>{
      if(!visibleSet.has(node)){
        releaseContinuousPage(node);
        return;
      }
      node.dataset.keepRendered='1';
      if(force){
        if(node.dataset.rendering==='1'){
          node.dataset.rerenderAfterRender='1';
        }else{
          releaseContinuousPage(node);
        }
      }
      if(node.dataset.rendered!=='1'&&node.dataset.rendering!=='1')pending.push(node);
    });
    for(const node of pending)await renderContinuousPage(Number(node.dataset.pdfContPage));
    updateContinuousPageFromViewport();
  };

  const getContinuousScrollRoot=()=>{
    const candidates=[stage,pdfSurface?.closest('.farast-reader-canvas')].filter(Boolean);
    return candidates.find(node=>{
      const overflow=getComputedStyle(node).overflowY;
      return (overflow==='auto'||overflow==='scroll'||overflow==='overlay')&&node.scrollHeight>node.clientHeight+1;
    })||stage;
  };

  const navigatePdfPage=async(number)=>{
    if(!pdfDoc)return;
    readerNavigationRevision++;
    const target=clamp(Number(number)||1,1,pdfDoc.numPages);
    if(continuousMode){
      const wrapper=continuousHost?.querySelector('[data-pdf-cont-page="'+target+'"]');
      if(!wrapper)return;
      const navigationSequence=++continuousNavigationSequence;
      continuousNavigationTarget=target;
      pdfPage=target;
      setPageControls(target,pdfDoc.numPages);
      const scrollRoot=getContinuousScrollRoot();
      const alignTarget=()=>{
        wrapper.scrollIntoView({behavior:'auto',block:'start'});
        if(!scrollRoot)return;
        const rootRect=scrollRoot.getBoundingClientRect();
        const pageRect=wrapper.getBoundingClientRect();
        const delta=pageRect.top-rootRect.top;
        if(Math.abs(delta)>1)scrollRoot.scrollTo({top:Math.max(0,scrollRoot.scrollTop+delta),behavior:'auto'});
      };
      try{
        alignTarget();
        await renderContinuousPage(target);
        // Rendering can change a placeholder's measured height and trigger scroll
        // anchoring. Re-align after layout settles before releasing observer updates.
        await new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve)));
        if(navigationSequence!==continuousNavigationSequence)return;
        alignTarget();
        pdfPage=target;
        setPageControls(target,pdfDoc.numPages);
      }finally{
        if(navigationSequence===continuousNavigationSequence)continuousNavigationTarget=null;
      }
      if(navigationSequence===continuousNavigationSequence)updateContinuousPageFromViewport();
    }else{
      await renderPdfPage(target);
    }
  };

  const THUMBNAIL_MAX_WIDTH=64,THUMBNAIL_MAX_HEIGHT=86;
  // Bound each RGBA thumbnail buffer to about 22 KB while keeping the page preview crisp.
  const buildPdfThumbs=async()=>{
    const pdfDocument=pdfDoc;
    const host=thumbsHost;
    if(!pdfDocument||!host)return;
    const totalPages=pdfDocument.numPages;
    host.querySelectorAll('.farast-reader-thumb[data-pdf-page]').forEach(t=>t.remove());
    const fragment=document.createDocumentFragment();
    for(let n=1;n<=totalPages;n++){
      const button=document.createElement('button');
      button.type='button';
      button.className='farast-reader-thumb'+(n===1?' is-active':'');
      button.dataset.pdfPage=String(n);
      button.setAttribute('aria-label','رفتن به صفحه '+n);
      button.setAttribute('aria-current',n===1?'page':'false');
      const preview=document.createElement('span');
      preview.className='farast-reader-thumb-preview';
      const canvas=document.createElement('canvas');
      canvas.width=THUMBNAIL_MAX_WIDTH;canvas.height=THUMBNAIL_MAX_HEIGHT;
      preview.append(canvas);
      const label=document.createElement('span');
      label.textContent='صفحه '+faNumber(n);
      button.append(preview,label);
      button.addEventListener('click',()=>navigatePdfPage(n).catch(showPdfError));
      fragment.append(button);
    }
    if(pdfDocument!==pdfDoc||host!==thumbsHost)return;
    host.append(fragment);
    // Render only thumbnails entering the sidebar viewport; never rasterize dozens
    // of off-screen pages just because a pdfDocument was opened.
    const renderThumbnail=async button=>{
      if(!button||button.dataset.thumbRendered==='1'||pdfDocument!==pdfDoc||host!==thumbsHost||!button.isConnected)return;
      button.dataset.thumbRendered='1';
      const pageNumber=Number(button.dataset.pdfPage);
      const canvas=button.querySelector('canvas');
      if(!canvas)return;
      let page=null;
      try{
        page=await pdfDocument.getPage(pageNumber);
        if(pdfDocument!==pdfDoc||host!==thumbsHost||!button.isConnected)return;
        const base=page.getViewport({scale:1});
        const viewport=page.getViewport({scale:Math.min(THUMBNAIL_MAX_WIDTH/base.width,THUMBNAIL_MAX_HEIGHT/base.height)});
        const ctx=canvas.getContext('2d',{alpha:false});
        if(!ctx){
          button.dataset.thumbRendered='0';
          button.setAttribute('aria-label','پیش‌نمایش صفحه '+faNumber(pageNumber)+' در دسترس نیست');
          return;
        }
        canvas.width=Math.max(1,Math.floor(viewport.width));
        canvas.height=Math.max(1,Math.floor(viewport.height));
        const task=page.render({canvasContext:ctx,viewport});
        await task.promise;
        if(pdfDocument!==pdfDoc||host!==thumbsHost||!button.isConnected){try{task.cancel();}catch(_){}return;}
        paintPdfWatermark(canvas);
      }catch(_){
        button.dataset.thumbRendered='0';
      }finally{
        try{page?.cleanup?.();}catch(_){}
      }
    };
    if('IntersectionObserver' in window){
      const observer=new IntersectionObserver(entries=>{
        entries.forEach(entry=>{
          if(pdfDocument!==pdfDoc||host!==thumbsHost){observer.disconnect();return;}
          if(entry.isIntersecting){
            observer.unobserve(entry.target);
            renderThumbnail(entry.target);
          }
        });
      },{root:thumbsHost.closest('.farast-reader-sidebar'),rootMargin:'160px 0px'});
      thumbsHost.querySelectorAll('.farast-reader-thumb[data-pdf-page]').forEach(button=>observer.observe(button));
    }else{
      for(const button of [...thumbsHost.querySelectorAll('.farast-reader-thumb[data-pdf-page]')].slice(0,4)){
        await renderThumbnail(button);
      }
    }
  };

  const loadPdfOutline=async()=>{
    const pdfDocument=pdfDoc;
    const host=outlineHost;
    const section=outlineSection;
    if(!pdfDocument||!host||!section){setSidebarTabAvailability('outline',false);return;}
    try{
      const outline=await pdfDocument.getOutline();
      if(pdfDocument!==pdfDoc||host!==outlineHost)return;
      host.replaceChildren();
      if(!outline?.length){setSidebarTabAvailability('outline',false);return;}
      const appendItems=async(items,depth=0)=>{
        for(const item of items||[]){
          if(pdfDocument!==pdfDoc||host!==outlineHost)return;
          let destination=item.dest;
          if(typeof destination==='string')destination=await pdfDocument.getDestination(destination);
          if(pdfDocument!==pdfDoc||host!==outlineHost)return;
          if(Array.isArray(destination)&&destination[0]){
            try{
              const page=(await pdfDocument.getPageIndex(destination[0]))+1;
              if(pdfDocument!==pdfDoc||host!==outlineHost)return;
              const button=document.createElement('button');
              button.type='button';
              button.textContent=item.title||('صفحه '+faNumber(page));
              button.style.paddingInlineStart=(8+depth*14)+'px';
              button.addEventListener('click',()=>navigatePdfPage(page).catch(showPdfError));
              host.append(button);
            }catch(_){}
          }
          if(item.items?.length)await appendItems(item.items,Math.min(depth+1,6));
        }
      };
      await appendItems(outline);
      if(pdfDocument===pdfDoc&&host===outlineHost)setSidebarTabAvailability('outline',Boolean(host.childElementCount));
    }catch(_){
      if(pdfDocument===pdfDoc&&host===outlineHost)setSidebarTabAvailability('outline',false);
    }
  };

  const getPdfOptionalContentEntries=config=>{
    if(!config)return [];
    // PDF.js 6.x exposes OptionalContentConfig as an iterable; retain the
    // getGroups fallback for older compatible distributions.
    if(typeof config[Symbol.iterator]==='function')return [...config];
    const groups=config.getGroups?.()||{};
    return groups instanceof Map?[...groups.entries()]:Object.entries(groups);
  };

  const refreshPdfLayerControls=()=>{
    if(!layersHost||!pdfOptionalContentConfig)return;
    const entries=getPdfOptionalContentEntries(pdfOptionalContentConfig);
    const inputs=[...layersHost.querySelectorAll('input[data-ocg-id]')];
    for(const [id,group] of entries){
      const input=inputs.find(item=>item.dataset.ocgId===String(id));
      if(input)input.checked=group.visible!==false;
    }
  };

  const loadPdfLayers=async()=>{
    const pdfDocument=pdfDoc;
    const host=layersHost;
    const section=layersSection;
    if(!pdfDocument||!section||!host){setSidebarTabAvailability('layers',false);return;}
    try{
      let config=pdfOptionalContentConfig;
      if(!config&&typeof pdfDocument.getOptionalContentConfig==='function'){
        config=await pdfDocument.getOptionalContentConfig({intent:'display'});
        if(pdfDocument!==pdfDoc||host!==layersHost)return;
        pdfOptionalContentConfig=config;
      }
      if(pdfDocument!==pdfDoc||host!==layersHost)return;
      const entries=getPdfOptionalContentEntries(config);
      root.dispatchEvent(new CustomEvent('farast:reader-pdf-layers-ready',{detail:{
        supported:typeof pdfDocument.getOptionalContentConfig==='function',
        count:entries.length,
        groups:entries.map(([id,group])=>({id:String(id),name:String(group?.name||''),visible:group?.visible!==false}))
      }}));
      host.replaceChildren();
      const visibleGroups=entries.filter(([,group])=>group&&typeof group==='object');
      if(!visibleGroups.length){setSidebarTabAvailability('layers',false);return;}
      const fragment=document.createDocumentFragment();
      visibleGroups.forEach(([id,group],index)=>{
        const label=document.createElement('label');
        label.className='farast-reader-layer-option';
        const input=document.createElement('input');
        input.type='checkbox';
        input.checked=group.visible!==false;
        input.dataset.ocgId=String(id);
        input.addEventListener('change',async()=>{
          if(pdfDocument!==pdfDoc||pdfOptionalContentConfig!==config)return;
          config.setVisibility(id,input.checked);
          refreshPdfLayerControls();
          try{
            if(continuousMode)await refreshContinuousVisiblePages(true);
            else await renderPdfPage(pdfPage);
          }catch(error){showPdfError(error);}
        });
        const name=document.createElement('span');
        name.textContent=String(group.name||('لایه '+faNumber(index+1)));
        label.append(input,name);
        fragment.append(label);
      });
      if(pdfDocument!==pdfDoc||host!==layersHost)return;
      host.append(fragment);
      setSidebarTabAvailability('layers',true);
    }catch(error){
      if(pdfDocument!==pdfDoc||host!==layersHost)return;
      root.dispatchEvent(new CustomEvent('farast:reader-pdf-layers-ready',{detail:{
        supported:typeof pdfDocument.getOptionalContentConfig==='function',
        count:0,
        groups:[],
        error:String(error?.message||error)
      }}));
      host.replaceChildren();
      setSidebarTabAvailability('layers',false);
    }
  };

  const loadPdfDocument=async()=>{
    const surface=activeArticle()?.querySelector('.farast-pdf-document');
    const nextUrl=surface?.dataset.pdfUrl;
    if(!surface||!nextUrl){showPdfError(new Error('PDF preview URL unavailable'));return;}
    if(root.classList.contains('is-native-pdf-fallback')&&activePdfUrl===nextUrl)return;
    if(activePdfUrl!==nextUrl)root.classList.remove('is-native-pdf-fallback');

    let loadGeneration=pdfLoadGeneration;
    if(activePdfUrl!==nextUrl){
      loadGeneration=++pdfLoadGeneration;
      pdfRenderSequence++;
      if(renderTask){try{renderTask.cancel();}catch(_){}renderTask=null;}
      continuousRenderGeneration++;
      releaseAllContinuousPages();
      const previousLoadingTask=pdfLoadingTask;
      pdfLoadingTask=null;pdfLoadingUrl=null;
      if(previousLoadingTask){try{previousLoadingTask.destroy().catch(()=>{});}catch(_){}}
      const previousDocument=pdfDoc;
      pdfDoc=null;
      if(previousDocument){try{await previousDocument.destroy();}catch(_){}}
      if(loadGeneration!==pdfLoadGeneration||!isPdf()||activeArticle()?.querySelector('.farast-pdf-document')?.dataset.pdfUrl!==nextUrl)return;
      continuousObserver?.disconnect();continuousObserver=null;continuousMode=false;
      clearContinuousFallback();
      pdfSurface?.classList.remove('is-continuous');
      if(continuousHost)continuousHost.innerHTML='';
      pdfSurface=surface;
      pdfCanvas=surface.querySelector('.farast-pdf-canvas');
      pdfLoading=surface.querySelector('.farast-pdf-loading');
      continuousHost=surface.querySelector('.farast-pdf-continuous-pages');
      activePdfUrl=nextUrl;
      searchRequest++;
      searchGroup?.setAttribute('aria-busy','false');
      if(searchCount)searchCount.textContent='';
      pdfPage=1;pdfMatches=[];matchIndex=-1;searchTotalMatches=0;pdfOptionalContentConfig=null;
      outlineHost?.replaceChildren();
      layersHost?.replaceChildren();
      setSidebarTabAvailability('outline',false);
      setSidebarTabAvailability('layers',false);
      activateSidebarTab('pages');
      scrollModeButton?.setAttribute('aria-pressed','false');
    }else{
      pdfSurface=surface;
      pdfCanvas=surface.querySelector('.farast-pdf-canvas');
      pdfLoading=surface.querySelector('.farast-pdf-loading');
      continuousHost=surface.querySelector('.farast-pdf-continuous-pages');
    }

    let attemptedLoadingTask=null;
    try{
      if(!pdfDoc){
        const pdfjs=await getPdfjs();
        if(loadGeneration!==pdfLoadGeneration||activePdfUrl!==nextUrl||!isPdf())return;
        pdfjs.GlobalWorkerOptions.workerSrc='/vendor/pdfjs/legacy/build/pdf.worker.mjs';
        let loadingTask=pdfLoadingTask;
        if(!loadingTask||pdfLoadingUrl!==nextUrl){
          loadingTask=pdfjs.getDocument({url:nextUrl,withCredentials:true,rangeChunkSize:1048576,isEvalSupported:false,useSystemFonts:true,cMapUrl:'/vendor/pdfjs/cmaps/',cMapPacked:true,standardFontDataUrl:'/vendor/pdfjs/standard_fonts/',wasmUrl:'/vendor/pdfjs/wasm/'});
          pdfLoadingTask=loadingTask;
          pdfLoadingUrl=nextUrl;
          loadingTask.onPassword=(updatePassword,reason)=>requestPdfPassword(updatePassword,reason,loadingTask);
        }
        attemptedLoadingTask=loadingTask;
        const loadedDocument=await loadingTask.promise;
        if(loadGeneration!==pdfLoadGeneration||activePdfUrl!==nextUrl||!isPdf()){
          if(pdfDoc!==loadedDocument){try{await loadedDocument.destroy();}catch(_){}}
          return;
        }
        pdfDoc=loadedDocument;
        if(pdfLoadingTask===loadingTask){pdfLoadingTask=null;pdfLoadingUrl=null;}
        if(typeof loadedDocument.getOptionalContentConfig==='function'){
          try{
            const optionalContentConfig=await loadedDocument.getOptionalContentConfig({intent:'display'});
            if(loadGeneration!==pdfLoadGeneration||pdfDoc!==loadedDocument||activePdfUrl!==nextUrl)return;
            pdfOptionalContentConfig=optionalContentConfig;
          }catch(_){
            if(loadGeneration!==pdfLoadGeneration||pdfDoc!==loadedDocument)return;
            pdfOptionalContentConfig=null;
          }
        }
      }
      const loadedDocument=pdfDoc;
      if(loadGeneration!==pdfLoadGeneration||!loadedDocument||activePdfUrl!==nextUrl||!isPdf())return;
      if(loadedDocument.isPureXfa){
        if(pdfLoading){
          pdfLoading.hidden=false;
          pdfLoading.style.display='grid';
          pdfLoading.textContent='این سند از فرم‌های XFA استفاده می‌کند؛ XFA در این خوانشگر پشتیبانی نمی‌شود. لطفاً نسخه استاندارد PDF یا فرم AcroForm را دریافت کنید.';
        }
        return;
      }
      if(pdfLoading)pdfLoading.hidden=true;
      await renderPdfPage(1);
      if(loadGeneration!==pdfLoadGeneration||pdfDoc!==loadedDocument||activePdfUrl!==nextUrl||!isPdf())return;
      await loadPdfOutline();
      if(loadGeneration!==pdfLoadGeneration||pdfDoc!==loadedDocument)return;
      await loadPdfLayers();
    }catch(error){
      if(attemptedLoadingTask&&pdfLoadingTask===attemptedLoadingTask&&error?.name!=='PasswordException'){
        pdfLoadingTask=null;pdfLoadingUrl=null;
        try{attemptedLoadingTask.destroy().catch(()=>{});}catch(_){}
      }
      if(loadGeneration!==pdfLoadGeneration||activePdfUrl!==nextUrl)return;
      if((error?.message==='PDF_ENGINE_MISSING'||error?.farastPdfEngineUnavailable)&&showNativePdfFallback(nextUrl))return;
      showPdfError(error);
    }
  };

  const loadPdf=()=>{
    const nextUrl=activeArticle()?.querySelector('.farast-pdf-document')?.dataset.pdfUrl;
    if(!nextUrl)return loadPdfDocument();
    if(pdfLoadPromise&&pdfLoadPromiseUrl===nextUrl)return pdfLoadPromise;
    const promise=loadPdfDocument();
    pdfLoadPromise=promise;
    pdfLoadPromiseUrl=nextUrl;
    const clear=()=>{
      if(pdfLoadPromise===promise){pdfLoadPromise=null;pdfLoadPromiseUrl=null;}
    };
    promise.then(clear,clear);
    return promise;
  };

  const requestPdfPassword=(updatePassword,reason,loadingTask)=>{
    const dialog=document.createElement('dialog');
    dialog.className='farast-pdf-password-dialog';
    dialog.setAttribute('aria-labelledby','farast-pdf-password-title');
    const form=document.createElement('form');
    form.className='farast-pdf-password-form';
    const title=document.createElement('strong');
    title.id='farast-pdf-password-title';
    title.textContent='این فایل PDF رمز عبور دارد';
    const help=document.createElement('p');
    help.textContent=reason===2?'رمز واردشده صحیح نبود. دوباره امتحان کنید.':'برای باز کردن سند، رمز عبور آن را وارد کنید.';
    const input=document.createElement('input');
    input.type='password';
    input.autocomplete='current-password';
    input.required=true;
    input.setAttribute('aria-label','رمز عبور فایل PDF');
    const actions=document.createElement('div');
    actions.className='farast-pdf-password-actions';
    const cancel=document.createElement('button');
    cancel.type='button';
    cancel.textContent='انصراف';
    const submit=document.createElement('button');
    submit.type='submit';
    submit.textContent='باز کردن سند';
    actions.append(cancel,submit);
    form.append(title,help,input,actions);
    dialog.append(form);
    document.body.append(dialog);
    let closed=false;
    const close=cancelled=>{
      if(closed)return;
      closed=true;
      if(dialog.open)dialog.close();
      dialog.remove();
      if(cancelled){
        if(pdfLoadingTask===loadingTask){pdfLoadingTask=null;pdfLoadingUrl=null;}
        loadingTask.destroy().catch(()=>{});
      }
    };
    cancel.addEventListener('click',()=>close(true));
    dialog.addEventListener('cancel',event=>{event.preventDefault();close(true);});
    form.addEventListener('submit',event=>{
      event.preventDefault();
      if(!input.value)return;
      const password=input.value;
      close(false);
      updatePassword(password);
    });
    dialog.showModal();
    input.focus();
  };

  const showNativePdfFallback=(url,message='نمایشگر پیشرفته PDF روی این سرور نصب نیست؛ نمایشگر داخلی مرورگر فعال شد. برای جست‌وجو، نشانک و حاشیه‌نویسی کامل، موتور PDF محلی باید نصب شود.')=>{
    const surface=activeArticle()?.querySelector('.farast-pdf-document');
    if(!surface||!url)return false;
    root.classList.add('is-native-pdf-fallback');
    const notice=document.createElement('p');
    notice.className='farast-pdf-native-notice';
    notice.textContent=message;
    const frame=document.createElement('iframe');
    frame.className='farast-pdf-native-frame';
    frame.src=url;
    frame.title='نمایش PDF با موتور داخلی مرورگر';
    frame.loading='eager';
    frame.referrerPolicy='no-referrer';
    frame.setAttribute('allowfullscreen','');
    surface.replaceChildren(notice,frame);
    surface.style.display='block';
    surface.style.width='100%';
    surface.style.maxWidth='100%';
    surface.style.minHeight='70vh';
    surface.style.height='calc(100vh - 230px)';
    return true;
  };

  const activateNativePdfFallback=()=>{
    const url=activePdfUrl;
    const surface=activeArticle()?.querySelector('.farast-pdf-document');
    if(!url||!surface)return false;
    continuousObserver?.disconnect();continuousObserver=null;clearContinuousFallback();
    continuousNavigationTarget=null;continuousMode=false;continuousRenderGeneration++;
    scrollModeButton?.setAttribute('aria-pressed','false');
    pdfSurface?.classList.remove('is-continuous');
    releaseAllContinuousPages();
    if(renderTask){try{renderTask.cancel();}catch(_){}renderTask=null;}
    const previousDocument=pdfDoc;
    pdfLoadGeneration++;
    pdfDoc=null;pdfOptionalContentConfig=null;pdfCanvas=null;pdfLoading=null;continuousHost=null;
    pdfLinkService=null;pdfLinkEventBus=null;pdfLinkDocument=null;
    if(previousDocument)Promise.resolve().then(()=>previousDocument.destroy()).catch(()=>{});
    return showNativePdfFallback(url,'مرورگر نتوانست بوم گرافیکی لازم برای رندر PDF را بسازد؛ نمایشگر داخلی مرورگر فعال شد. برای امکانات پیشرفتهٔ جست‌وجو و حاشیه‌نویسی، از مرورگری با پشتیبانی کامل Canvas استفاده کنید.');
  };

  const showPdfError=error=>{
    const name=String(error?.name||'');
    let message='بارگذاری سند انجام نشد. اتصال را بررسی کنید یا فایل PDF دیگری را امتحان کنید.';
    if(error?.message==='PDF_ENGINE_MISSING')message='موتور PDF محلی روی این سرور کامل نصب نشده است؛ فایل‌های PDF.js، Worker، نقشه‌های CMap و فونت‌های استاندارد باید در مسیر محلی برنامه قرار داشته باشند.';
    else if(Number(error?.status)===403)message='دسترسی به PDF رد شد؛ حساب کاربری یا مجوز مطالعه این محصول را بررسی کنید.';
    else if(Number(error?.status)===404)message='فایل PDF اصلی در فضای خصوصی پیدا نشد؛ مدیر محصول باید فایل را دوباره بارگذاری و پردازش کند.';
    else if(Number(error?.status)===416)message='بازه درخواستی از فایل PDF معتبر نیست؛ بارگذاری صفحه را دوباره امتحان کنید.';
    else if(name==='InvalidPDFException'||name==='FormatError')message='ساختار این فایل PDF معتبر نیست یا بخشی از آن آسیب دیده است.';
    else if(name==='MissingPDFException')message='فایل PDF دیگر در دسترس نیست یا نشانی آن معتبر نیست.';
    else if(name==='PasswordException')message='رمز عبور فایل PDF پذیرفته نشد یا دسترسی به سند ممکن نیست.';
    else if(name==='UnexpectedResponseException')message='سرور پاسخ قابل‌استفاده‌ای برای فایل PDF ارسال نکرد.';
    else if(error?.message==='PDF_CANVAS_CONTEXT_UNAVAILABLE')message='مرورگر نتوانست بوم گرافیکی PDF را بسازد و نمایشگر داخلی نیز در دسترس نیست. مرورگر دیگری را امتحان کنید.';
    else if(name==='AbortException'||name==='RenderingCancelledException')message='بارگذاری یا نمایش صفحه لغو شد؛ می‌توانید دوباره تلاش کنید.';
    if(!pdfLoading){
      const surface=activeArticle()?.querySelector('.farast-pdf-document');
      if(surface){
        pdfLoading=surface.querySelector('.farast-pdf-loading');
        if(!pdfLoading){
          pdfLoading=document.createElement('div');
          pdfLoading.className='farast-pdf-loading';
          pdfLoading.setAttribute('role','status');
          surface.prepend(pdfLoading);
        }
      }
    }
    if(pdfLoading){
      pdfLoading.hidden=false;
      pdfLoading.style.display='grid';
      pdfLoading.replaceChildren();
      const text=document.createElement('p');
      text.textContent=message;
      pdfLoading.append(text);
      if(error?.message!=='PDF_ENGINE_MISSING'){
        const retry=document.createElement('button');
        retry.type='button';
        retry.className='farast-pdf-retry';
        retry.textContent='تلاش دوباره';
        retry.addEventListener('click',()=>{pdfLoading.hidden=true;showItem(itemIndex).catch(showPdfError);});
        pdfLoading.append(retry);
      }
    }
    console.error('FARAST reader PDF error',error);
  };

  const showItem=async(index)=>{
    readerNavigationRevision++;
    const navigationRevision=readerNavigationRevision;
    const nextIndex=clamp(Number(index)||0,0,articles.length-1);
    if(nextIndex!==itemIndex){searchRequest++;pdfMatches=[];matchIndex=-1;}
    itemIndex=nextIndex;
    articles.forEach((article,i)=>article.classList.toggle('is-active',i===itemIndex));
    root.dispatchEvent(new CustomEvent('farast:reader-section-change', { detail: { section: itemIndex } }));
    if(!isPdf()&&continuousMode){
      continuousRenderGeneration++;continuousMode=false;continuousObserver?.disconnect();continuousObserver=null;clearContinuousFallback();
      releaseAllContinuousPages();
      pdfSurface?.classList.remove('is-continuous');
      if(continuousHost)continuousHost.innerHTML='';
      scrollModeButton?.setAttribute('aria-pressed','false');
    }
    const pdfActive=isPdf();
    if(!pdfActive)root.classList.remove('is-native-pdf-fallback');
    if(!pdfActive&&(pdfDoc||pdfLoadingTask||activePdfUrl||pdfLoadPromise)){
      pdfLoadGeneration++;
      pdfRenderSequence++;
      pdfLoadPromise=null;pdfLoadPromiseUrl=null;
      const pendingPdfLoad=pdfLoadingTask;
      pdfLoadingTask=null;pdfLoadingUrl=null;
      if(pendingPdfLoad){try{pendingPdfLoad.destroy().catch(()=>{});}catch(_){}}
      continuousRenderGeneration++;
      if(renderTask){try{renderTask.cancel();}catch(_){}renderTask=null;}
      continuousRenderGeneration++;continuousObserver?.disconnect();continuousObserver=null;clearContinuousFallback();continuousMode=false;
      releaseAllContinuousPages();
      const previousDocument=pdfDoc;
      pdfDoc=null;activePdfUrl=null;pdfCanvas=null;pdfSurface=null;pdfLoading=null;continuousHost=null;
      scrollModeButton?.setAttribute('aria-pressed','false');
      if(previousDocument){try{await previousDocument.destroy();}catch(_){}}
      if(readerNavigationRevision!==navigationRevision)return;
    }
    if(scrollModeButton)scrollModeButton.hidden=!pdfActive;
    if(searchGroup)searchGroup.hidden=!pdfActive;
    if(!pdfActive){
      outlineHost?.replaceChildren();
      layersHost?.replaceChildren();
      setSidebarTabAvailability('outline',false);
      setSidebarTabAvailability('layers',false);
      activateSidebarTab('pages');
    }
    if(rotateButton)rotateButton.hidden=Boolean(activeArticle()?.querySelector('.farast-xlsx-frame'));
    root.querySelectorAll('.farast-reader-thumb[data-goto]').forEach(thumb=>{
      const active=Number(thumb.dataset.goto)===itemIndex;
      thumb.classList.toggle('is-active',active);
      thumb.setAttribute('aria-current',active?'page':'false');
    });
    root.querySelectorAll('.farast-reader-thumb[data-pdf-page]').forEach(t=>t.remove());
    if(isPdf()){
      await loadPdf();
      if(readerNavigationRevision!==navigationRevision)return;
      if(pdfDoc)await buildPdfThumbs();
    }else{
      setPageControls(itemIndex+1,articles.length);
      zoom=1;rotation=0;setZoomLabel();
      activeArticle()?.style.setProperty('--reader-zoom','1');
    }
    stage?.scrollTo({top:0,behavior:'smooth'});
  };

  const setZoom=async(next)=>{
    zoom=clamp(next,.6,2.5);
    setZoomLabel();
    if(isPdf()&&pdfDoc){if(continuousMode)await refreshContinuousVisiblePages();else await renderPdfPage(pdfPage);}
    else activeArticle()?.style.setProperty('--reader-zoom',String(zoom));
  };

  const fitWidth=async()=>{
    zoom=0;
    setZoomLabel();
    if(isPdf()&&pdfDoc){if(continuousMode)await refreshContinuousVisiblePages();else await renderPdfPage(pdfPage);}
    else setZoom(1);
  };

  const fitPage=async()=>{
    zoom=-1;
    setZoomLabel();
    if(isPdf()&&pdfDoc){if(continuousMode)await refreshContinuousVisiblePages();else await renderPdfPage(pdfPage);}
    else setZoom(1);
  };

  const updateSearchCount=()=>{
    if(!searchCount)return;
    if(!pdfMatches.length){searchCount.textContent=searchTotalMatches?'بدون نتیجه':'';return;}
    searchCount.textContent=faNumber(matchIndex+1)+' / '+faNumber(pdfMatches.length)+' صفحه نتیجه · '+faNumber(searchTotalMatches)+' تطبیق';
  };

  const searchPdf=async()=>{
    const request=++searchRequest;
    const query=normalizePdfSearchText(searchInput?.value||'');
    if(!query){
      pdfMatches=[];matchIndex=-1;searchTotalMatches=0;
      if(searchCount)searchCount.textContent='';
      searchGroup?.setAttribute('aria-busy','false');
      if(isPdf()&&pdfDoc){
        if(continuousMode)await refreshContinuousVisiblePages();
        else await renderPdfPage(pdfPage);
      }
      return;
    }
    const searchDocument=pdfDoc;
    if(!searchDocument){
      if(searchCount)searchCount.textContent='سند هنوز بارگذاری نشده';
      searchGroup?.setAttribute('aria-busy','false');
      return;
    }

    pdfMatches=[];matchIndex=-1;searchTotalMatches=0;
    const totalPages=searchDocument.numPages;
    const pageResults=new Array(totalPages);
    const progressInterval=Math.max(1,Math.ceil(totalPages/20));
    let nextPage=1,completedPages=0;
    const updateSearchProgress=()=>{
      if(searchCount)searchCount.textContent='جست‌وجو در '+faNumber(completedPages)+' از '+faNumber(totalPages)+' صفحه';
    };
    searchGroup?.setAttribute('aria-busy','true');
    updateSearchProgress();

    const scanWorker=async()=>{
      while(request===searchRequest){
        const pageNumber=nextPage++;
        if(pageNumber>totalPages)return;
        const page=await searchDocument.getPage(pageNumber);
        try{
          if(request!==searchRequest||searchDocument!==pdfDoc)return;
          const content=await page.getTextContent();
          if(request!==searchRequest||searchDocument!==pdfDoc)return;
          const pageText=normalizePdfSearchText(content.items.map(item=>item.str||'').join(' '));
          const count=countPdfSearchMatches(pageText,query);
          if(count>0)pageResults[pageNumber-1]={page:pageNumber,count};
          completedPages++;
          if(completedPages===totalPages||completedPages%progressInterval===0)updateSearchProgress();
        }finally{
          try{page.cleanup?.();}catch(_){}
        }
      }
    };

    try{
      const workerCount=Math.min(4,totalPages);
      const outcomes=await Promise.allSettled(Array.from({length:workerCount},()=>scanWorker()));
      if(request!==searchRequest||searchDocument!==pdfDoc)return;
      const failure=outcomes.find(outcome=>outcome.status==='rejected');
      if(failure)throw failure.reason;
      pdfMatches=pageResults.filter(Boolean);
      searchTotalMatches=pdfMatches.reduce((total,match)=>total+match.count,0);
      if(pdfMatches.length){
        matchIndex=0;
        await navigatePdfPage(pdfMatches[0].page);
        if(request===searchRequest)updateSearchCount();
      }else{
        if(searchCount)searchCount.textContent='بدون نتیجه';
        if(isPdf()&&pdfDoc){
          if(continuousMode)await refreshContinuousVisiblePages();
          else await renderPdfPage(pdfPage);
        }
      }
    }finally{
      if(request===searchRequest)searchGroup?.setAttribute('aria-busy','false');
    }
  };

  root.querySelector('#reader-prev')?.addEventListener('click',()=>{
    if(isPdf()&&pdfDoc)navigatePdfPage(pdfPage-1).catch(showPdfError);
    else showItem(itemIndex-1);
  });
  root.querySelector('#reader-next')?.addEventListener('click',()=>{
    if(isPdf()&&pdfDoc)navigatePdfPage(pdfPage+1).catch(showPdfError);
    else showItem(itemIndex+1);
  });
  root.querySelectorAll('.farast-reader-thumb[data-goto]').forEach(t=>t.addEventListener('click',()=>showItem(Number(t.dataset.goto))));
  pageInput?.addEventListener('change',()=>{
    const value=Number(pageInput.value)||1;
    if(isPdf()&&pdfDoc)navigatePdfPage(value).catch(showPdfError);
    else showItem(value-1);
  });
  zoomPresetSelect?.addEventListener('change',()=>{
    const percent=Number(zoomPresetSelect.value);
    if(Number.isFinite(percent)&&percent>=60&&percent<=250)setZoom(percent/100).catch(showPdfError);
  });
  root.querySelector('#reader-zoom-in')?.addEventListener('click',()=>setZoom(zoom<=0?1.1:zoom+.1).catch(showPdfError));
  root.querySelector('#reader-zoom-out')?.addEventListener('click',()=>setZoom(zoom<=0?.9:zoom-.1).catch(showPdfError));
  root.querySelector('#reader-fit')?.addEventListener('click',()=>fitWidth().catch(showPdfError));
  root.querySelector('#reader-fit-page')?.addEventListener('click',()=>fitPage().catch(showPdfError));
  root.querySelector('#reader-rotate')?.addEventListener('click',()=>{rotation=(rotation+90)%360;if(isPdf()&&pdfDoc){if(continuousMode)refreshContinuousVisiblePages().catch(showPdfError);else renderPdfPage(pdfPage).catch(showPdfError);}else activeArticle()?.querySelector('img')?.style.setProperty('transform','rotate('+rotation+'deg) scale('+zoom+')');});
  scrollModeButton?.addEventListener('click',async()=>{
    if(!isPdf()||!pdfDoc||scrollModeButton.disabled)return;
    scrollModeButton.disabled=true;
    try{
      continuousMode=!continuousMode;
      scrollModeButton.setAttribute('aria-pressed',String(continuousMode));
      scrollModeButton.title=continuousMode?'بازگشت به تک‌صفحه‌ای':'پیمایش پیوسته';
      scrollModeButton.setAttribute('aria-label',scrollModeButton.title);
      if(continuousMode){
        await buildContinuousPages();
        await navigatePdfPage(pdfPage);
      }else{
        continuousRenderGeneration++;
        continuousObserver?.disconnect();continuousObserver=null;clearContinuousFallback();
        releaseAllContinuousPages();
        pdfSurface?.classList.remove('is-continuous');
        if(continuousHost){continuousHost.innerHTML='';continuousHost.hidden=true;}
        if(pdfSurface){pdfSurface.style.width='';pdfSurface.style.minHeight='';}
        await renderPdfPage(pdfPage);
      }
    }finally{
      scrollModeButton.disabled=false;
    }
  });
  const moveSearchMatch=async(direction)=>{
    if(!pdfMatches.length)return;
    matchIndex=(matchIndex+direction+pdfMatches.length)%pdfMatches.length;
    await navigatePdfPage(pdfMatches[matchIndex].page);
    updateSearchCount();
  };
  bookmarkButton?.addEventListener('click',()=>{
    const current=currentPosition();
    const index=readerState.bookmarks.findIndex(item=>samePosition(item,current));
    if(index>=0)readerState.bookmarks.splice(index,1);
    else readerState.bookmarks.unshift(current);
    readerState.bookmarks=readerState.bookmarks.slice(0,100);
    persistReaderState();renderBookmarks();refreshBookmarkButton();queueRemoteSync();
  });
  bookmarksOpenButton?.addEventListener('click',()=>{
    const open=bookmarksPanel?.hidden!==false;
    if(bookmarksPanel){bookmarksPanel.hidden=!open;if(open)renderBookmarks();}
    bookmarksOpenButton.setAttribute('aria-expanded',String(open));
    bookmarksOpenButton.title=open?'بستن نشانک‌ها':'نمایش نشانک‌ها';
    bookmarksOpenButton.setAttribute('aria-label',bookmarksOpenButton.title);
  });
  resumeButton?.addEventListener('click',async()=>{
    const saved=readerState.progress;
    if(!saved)return;
    try{
      await showItem(saved.section);
      if(isPdf()&&pdfDoc&&saved.page>1)await navigatePdfPage(saved.page);
      refreshResumeButton();
    }catch(error){showPdfError(error);}
  });
  root.querySelector('#reader-search')?.addEventListener('click',()=>searchPdf().catch(showPdfError));
  root.querySelector('#reader-search-prev')?.addEventListener('click',()=>moveSearchMatch(-1).catch(showPdfError));
  root.querySelector('#reader-search-next')?.addEventListener('click',()=>moveSearchMatch(1).catch(showPdfError));
  searchInput?.addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();searchPdf().catch(showPdfError);}});
  root.querySelector('#reader-thumbs-toggle')?.addEventListener('click',e=>{const hidden=root.classList.toggle('is-sidebar-hidden');e.currentTarget.setAttribute('aria-expanded',String(!hidden));e.currentTarget.title=hidden?'نمایش فهرست صفحات':'پنهان‌کردن فهرست صفحات';e.currentTarget.setAttribute('aria-label',e.currentTarget.title);});
  root.querySelector('#reader-theme')?.addEventListener('click',()=>{root.dataset.theme=root.dataset.theme==='light'?'dark':'light';});
  root.querySelector('#reader-fs')?.addEventListener('click',async()=>{try{if(!document.fullscreenElement)await root.requestFullscreen?.();else await document.exitFullscreen?.();}catch(_){root.classList.toggle('is-fullscreen-fallback');}});
  const isEditableTarget=target=>target instanceof Element&&Boolean(target.closest('input,textarea,select,[contenteditable="true"]'));
  const isReaderSpeechTarget=target=>target instanceof Element&&Boolean(target.closest('.farast-pdf-text-layer,.farast-pdf-cont-text,[data-reader-text-layer],.reader-document-word,.reader-document-sentence,.reader-document-paragraph,.reader-document-heading,.reader-document-cell,.reader-document-row'));
  document.addEventListener('keydown',e=>{
    const key=e.key.toLowerCase();
    const modifier=e.ctrlKey||e.metaKey;
    if(modifier&&key==='f'){e.preventDefault();searchInput?.focus();searchInput?.select();return;}
    if(modifier&&key==='g'){e.preventDefault();moveSearchMatch(e.shiftKey?-1:1).catch(showPdfError);return;}
    // Print/save must stay blocked even while focus is inside the search or page controls.
    if(modifier&&['p','s'].includes(key)){e.preventDefault();e.stopPropagation();return;}
    if(isEditableTarget(e.target)||isReaderSpeechTarget(e.target))return;
    if(e.key==='ArrowLeft'||e.key==='ArrowDown'||e.key==='PageDown'){e.preventDefault();root.querySelector('#reader-next')?.click();}
    if(e.key==='ArrowRight'||e.key==='ArrowUp'||e.key==='PageUp'){e.preventDefault();root.querySelector('#reader-prev')?.click();}
    if(e.key==='Home'){
      e.preventDefault();
      if(isPdf()){if(pdfDoc)navigatePdfPage(1).catch(showPdfError);}
      else showItem(0).catch(showPdfError);
    }
    if(e.key==='End'){
      e.preventDefault();
      if(isPdf()){if(pdfDoc)navigatePdfPage(pdfDoc.numPages).catch(showPdfError);}
      else showItem(articles.length-1).catch(showPdfError);
    }
    if(e.key==='+'||e.key==='='){e.preventDefault();root.querySelector('#reader-zoom-in')?.click();}
    if(e.key==='-'){e.preventDefault();root.querySelector('#reader-zoom-out')?.click();}
    if(key==='f'){e.preventDefault();root.querySelector('#reader-fs')?.click();}
    if(key==='b'){e.preventDefault();bookmarkButton?.click();}
    if(modifier&&['c','x'].includes(key))e.preventDefault();
  });
  root.addEventListener('contextmenu',e=>e.preventDefault());
  root.addEventListener('copy',e=>e.preventDefault());
  root.addEventListener('cut',e=>e.preventDefault());
  root.addEventListener('paste',e=>{if(!isEditableTarget(e.target))e.preventDefault();});
  root.addEventListener('selectstart',e=>{const path=e.composedPath?.()||[];const readerText=isReaderSpeechTarget(e.target)||path.some(node=>node instanceof Element&&node.matches('.farast-pdf-text-layer,.farast-pdf-cont-text,[data-reader-text-layer]'));if(!isEditableTarget(e.target)&&!readerText)e.preventDefault();});
  root.addEventListener('dragstart',e=>e.preventDefault());
  window.addEventListener('resize',()=>{if(isPdf()&&pdfDoc&&zoom<=0){if(continuousMode)refreshContinuousVisiblePages().catch(showPdfError);else renderPdfPage(pdfPage).catch(showPdfError);}});
  setZoomLabel();
  renderBookmarks();
  refreshBookmarkButton();
  const startupNavigationRevision=readerNavigationRevision;
  let startupNavigationWasUserInitiated=false;
  restoreDurableReaderState().then(()=>loadRemoteReaderState()).finally(()=>{
    // Do not let delayed startup work undo navigation already initiated by the reader.
    startupNavigationWasUserInitiated=readerNavigationRevision!==startupNavigationRevision;
    if(!startupNavigationWasUserInitiated)return showItem(0);
  }).then(()=>{
    restoringInitial=false;
    if(startupNavigationWasUserInitiated)saveReaderProgress();
    refreshResumeButton();
    refreshBookmarkButton();
  }).catch(showPdfError);
})();
