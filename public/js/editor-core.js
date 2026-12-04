(()=>{
'use strict';
const ready=fn=>document.readyState==='loading'?document.addEventListener('DOMContentLoaded',fn,{once:true}):fn();
ready(()=>{
const app=document.getElementById('farastWord');if(!app)return;
const $=s=>document.querySelector(s), $$=s=>[...document.querySelectorAll(s)], csrf=$('meta[name="csrf-token"]')?.content||'';
const nf=n=>new Intl.NumberFormat('fa-IR').format(Number(n||0));
const state={documentId:app.dataset.documentId?Number(app.dataset.documentId):null,revision:0,dirty:false,saving:false,saveQueued:false,zoom:1,model:null,selection:null,history:[],historyIndex:-1,historyTimer:null,lastSelection:null,rendering:false,online:navigator.onLine,pageSettings:{paper:'A4',orientation:'portrait',margin:'normal',direction:'rtl',fontFamily:'B Nazanin',fontSize:16,header:'',footer:'',differentFirstPage:false},comments:[],review:[],transactionSeq:0,transactions:[],localRevision:0};
const api=async(url,options={})=>{const o={...options,headers:{...(options.headers||{}),Accept:'application/json','X-CSRF-TOKEN':csrf}};const r=await fetch(url,o);let j={};try{j=await r.json()}catch{}if(!r.ok){const e=new Error(j.message||j.user_message||'خطا در ارتباط با سرور');e.status=r.status;e.data=j;throw e}return j};
const uid=()=>crypto?.randomUUID?.()||'b-'+Date.now().toString(36)+'-'+Math.random().toString(36).slice(2);
const normalizeFa=s=>String(s??'').replace(/[يى]/g,'ی').replace(/ك/g,'ک').replace(/ۀ/g,'هٔ').replace(/\u0640/g,'').replace(/\u200c{2,}/g,'\u200c');
const setStatus=(text,type='info')=>{const a=$('#statusText'),b=$('#saveState');if(a)a.textContent=text;if(b){b.textContent=text;b.dataset.state=type}};
const toast=(text,type='info')=>{let x=$('#farastEditorMessage');if(!x){x=document.createElement('div');x.id='farastEditorMessage';document.body.appendChild(x)}x.textContent=text;x.dataset.type=type;clearTimeout(x._timer);x._timer=setTimeout(()=>x.remove(),2800)};
const escapeHtml=s=>String(s??'').replace(/[&<>"']/g,m=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[m]));
const getEditors=()=>$$('.farast-editor');
// Canonical coordinates are section/block plus an optional list item or table cell. Offsets are UTF-16 code units (matching JS strings and DOM offsets); ranges retain anchor/focus direction while start/end are ordered. DOM Range objects are transient adapter values and are never stored in canonical selection state.
const editorOffsetUnit='utf16';
const locateDocumentBlock=(blockId,model=state.model)=>{
  const sections=model?.sections||[];
  for(let sectionIndex=0;sectionIndex<sections.length;sectionIndex++){
    const section=sections[sectionIndex],blocks=section.blocks||[];
    const blockIndex=blocks.findIndex(block=>block.id===blockId);
    if(blockIndex>=0)return{section,sectionIndex,block:blocks[blockIndex],blockIndex};
  }
  return null;
};
const normalizeDocumentPosition=(value,model=state.model)=>{
  if(!value||typeof value!=='object'||(value.offsetUnit&&value.offsetUnit!==editorOffsetUnit))return null;
  const located=locateDocumentBlock(value.blockId,model);
  if(!located||(value.sectionId&&value.sectionId!==located.section.id))return null;
  const {section,block}=located;
  if(value.itemId&&value.cellId)return null;
  let item=null,cell=null;
  if(value.itemId){
    if(block.type!=='list')return null;
    item=(block.items||[]).find(entry=>entry.id===value.itemId)||null;
    if(!item)return null;
  }
  if(value.cellId){
    if(block.type!=='table')return null;
    cell=(block.rows||[]).flatMap(row=>row.cells||[]).find(entry=>entry.id===value.cellId)||null;
    if(!cell)return null;
  }
  const runs=cell?.runs||item?.runs||block.runs||[];
  const rawOffset=Number(value.offset??0);
  if(!Number.isFinite(rawOffset))return null;
  const offset=Math.min(Math.max(0,Math.trunc(rawOffset)),runsText(runs).length);
  return{
    sectionId:section.id,
    blockId:block.id,
    ...(item?{itemId:item.id}:{}),
    ...(cell?{cellId:cell.id}:{}),
    offset,
    affinity:value.affinity==='upstream'?'upstream':'downstream',
    offsetUnit:editorOffsetUnit
  };
};
const compareDocumentPositions=(left,right,model=state.model)=>{
  const a=normalizeDocumentPosition(left,model),b=normalizeDocumentPosition(right,model);
  if(!a||!b)return null;
  const la=locateDocumentBlock(a.blockId,model),lb=locateDocumentBlock(b.blockId,model);
  if(la.sectionIndex!==lb.sectionIndex)return la.sectionIndex<lb.sectionIndex?-1:1;
  if(la.blockIndex!==lb.blockIndex)return la.blockIndex<lb.blockIndex?-1:1;
  if(a.itemId||b.itemId){
    if(!a.itemId)return -1;
    if(!b.itemId)return 1;
    const items=la.block.items||[],ai=items.findIndex(item=>item.id===a.itemId),bi=items.findIndex(item=>item.id===b.itemId);
    if(ai!==bi)return ai<bi?-1:1;
  }
  if(a.cellId||b.cellId){
    if(!a.cellId)return -1;
    if(!b.cellId)return 1;
    const cells=(la.block.rows||[]).flatMap(row=>row.cells||[]),ai=cells.findIndex(cell=>cell.id===a.cellId),bi=cells.findIndex(cell=>cell.id===b.cellId);
    if(ai!==bi)return ai<bi?-1:1;
  }
  return a.offset===b.offset?0:(a.offset<b.offset?-1:1);
};
const normalizeDocumentRange=(value,model=state.model)=>{
  if(!value||typeof value!=='object')return null;
  const backward=value.direction==='backward';
  const anchor=normalizeDocumentPosition(value.anchor||(backward?value.end:value.start),model);
  const focus=normalizeDocumentPosition(value.focus||(backward?value.start:(value.end||value.start)),model);
  if(!anchor||!focus)return null;
  const comparison=compareDocumentPositions(anchor,focus,model);
  if(comparison===null)return null;
  const direction=comparison<=0?'forward':'backward';
  return{
    anchor,
    focus,
    start:comparison<=0?anchor:focus,
    end:comparison<=0?focus:anchor,
    direction,
    collapsed:comparison===0,
    offsetUnit:editorOffsetUnit
  };
};
const getSelectionInfo=()=>{
  const selection=getSelection();
  if(!selection||!selection.rangeCount)return null;
  const blockModelId=node=>node?.dataset?.layoutSourceId||node?.closest?.('[data-layout-source-id]')?.dataset?.layoutSourceId||node?.dataset?.blockId;
  const point=(node,offset)=>{
    let el=node?.nodeType===1?node:node?.parentElement;
    let block=el?.closest?.('[data-block-id]');
    if(!block){
      const editor=el?.closest?.('.farast-editor');
      if(!editor)return null;
      const modelBlocks=state.model?.sections?.flatMap(section=>section.blocks||[])||[];
      let topLevel=el;
      while(topLevel?.parentElement&&topLevel.parentElement!==editor)topLevel=topLevel.parentElement;
      if(topLevel?.parentElement===editor){
        let globalIndex=0;
        for(const current of getEditors()){
          const children=[...current.children].filter(child=>child.nodeType===1);
          if(current===editor){
            const localIndex=children.indexOf(topLevel);
            if(localIndex>=0)globalIndex+=localIndex;
            break;
          }
          globalIndex+=children.length;
        }
        const fallbackBlock=modelBlocks[globalIndex]||(modelBlocks.length===1?modelBlocks[0]:null);
        if(fallbackBlock?.id){
          topLevel.dataset.blockId=String(fallbackBlock.id);
          block=topLevel;
        }
      }
      if(!block){
        const blocks=[...editor.querySelectorAll('[data-block-id]')];
        if(!blocks.length)return null;
        const rootTextNodes=[...(editor.childNodes||[])].filter(n=>n.nodeType===3);
        if(rootTextNodes.length&&(node===editor||node?.parentElement===editor)){
          let rootOffset=0;
          if(node===editor){for(let i=0;i<Math.min(offset,editor.childNodes.length);i++)rootOffset+=(editor.childNodes[i]?.textContent||'').length}
          else{for(const child of editor.childNodes){if(child===node)break;rootOffset+=(child.textContent||'').length}rootOffset+=Math.max(0,offset)}
          return{blockId:blockModelId(blocks[0]),offset:rootOffset,offsetUnit:editorOffsetUnit};
        }
        block=offset<=0?blocks[0]:blocks[blocks.length-1];
        return{blockId:blockModelId(block),offset:offset<=0?0:(block.textContent?.length||0),offsetUnit:editorOffsetUnit};
      }
    }
    const owner=el?.closest?.('[data-cell-id]')||el?.closest?.('[data-item-id]')||block;
    const range=document.createRange();
    range.selectNodeContents(owner);
    try{range.setEnd(node,offset)}catch{return{blockId:blockModelId(block),offset:0,offsetUnit:editorOffsetUnit}}
    const itemEl=el?.closest?.('[data-item-id]'),cellEl=el?.closest?.('[data-cell-id]');
    return{
      blockId:blockModelId(block),
      offset:range.toString().length,
      itemId:itemEl?.dataset.itemId||undefined,
      cellId:cellEl?.dataset.cellId||undefined,
      offsetUnit:editorOffsetUnit
    };
  };
  const anchor=point(selection.anchorNode,selection.anchorOffset);
  const focus=point(selection.focusNode,selection.focusOffset);
  const range=normalizeDocumentRange({anchor,focus});
  if(!range)return null;
  return{
    ...range,
    ...(range.start.itemId&&range.start.itemId===range.end.itemId?{itemId:range.start.itemId}:{}),
    ...(range.start.cellId&&range.start.cellId===range.end.cellId?{cellId:range.start.cellId}:{}),
    blockId:range.start.blockId,
    startOffset:range.start.offset,
    endOffset:range.end.offset,
    text:selection.toString()
  };
};
const restoreSelection=info=>{
  if(!info)return false;
  const legacyStart=info.start||{blockId:info.blockId,offset:info.startOffset||0};
  const legacyEnd=info.end||{blockId:info.blockId,offset:info.endOffset??info.startOffset??0};
  const range=normalizeDocumentRange({
    anchor:info.anchor||(info.direction==='backward'?legacyEnd:legacyStart),
    focus:info.focus||(info.direction==='backward'?legacyStart:legacyEnd),
    direction:info.direction
  });
  if(!range)return false;
  const resolve=position=>{
    const block=document.querySelector('[data-layout-source-id="'+CSS.escape(position.blockId)+'"],[data-block-id="'+CSS.escape(position.blockId)+'"]');
    if(!block)return null;
    const owner=position.cellId?block.querySelector('[data-cell-id="'+CSS.escape(position.cellId)+'"]'):position.itemId?block.querySelector('[data-item-id="'+CSS.escape(position.itemId)+'"]'):block;
    if(!owner)return null;
    const walker=document.createTreeWalker(owner,NodeFilter.SHOW_TEXT);
    let node,total=0,last=null;
    while(node=walker.nextNode()){
      last=node;
      const length=node.nodeValue?.length||0;
      if(position.offset<=total+length)return{node,offset:Math.max(0,position.offset-total)};
      total+=length;
    }
    return last?{node:last,offset:last.nodeValue?.length||0}:{node:owner,offset:owner.childNodes.length};
  };
  const anchor=resolve(range.anchor),focus=resolve(range.focus);
  if(!anchor||!focus)return false;
  const selection=getSelection();
  if(!selection)return false;
  try{
    selection.removeAllRanges();
    if(typeof selection.setBaseAndExtent==='function'){
      selection.setBaseAndExtent(anchor.node,anchor.offset,focus.node,focus.offset);
    }else{
      const start=resolve(range.start),end=resolve(range.end);
      if(!start||!end)return false;
      const domRange=document.createRange();
      domRange.setStart(start.node,start.offset);
      domRange.setEnd(end.node,end.offset);
      selection.addRange(domRange);
      if(range.direction==='backward'&&typeof selection.extend==='function'){
        selection.collapse(focus.node,focus.offset);
        selection.extend(anchor.node,anchor.offset);
      }
    }
    return true;
  }catch{return false}
};
const currentRange=()=>{const selection=getSelection();return selection?.rangeCount?selection.getRangeAt(0):null};
const blockFromNode=node=>{let x=node?.nodeType===1?node:node?.parentElement;return x?.closest?.('[data-block-id]')||null};
const cloneModel=model=>model?JSON.parse(JSON.stringify(model)):null;
const sameModel=(a,b)=>JSON.stringify(a)===JSON.stringify(b);
const styleFromElement=node=>{const style=node?.style||{},out={};if(node?.closest?.('strong,b'))out.bold=true;if(node?.closest?.('em,i'))out.italic=true;if(node?.closest?.('u'))out.underline=true;if(node?.closest?.('s,strike'))out.strike=true;if(style.fontFamily)out.fontFamily=style.fontFamily;if(style.fontSize)out.fontSize=style.fontSize;if(style.color)out.color=style.color;if(style.backgroundColor)out.highlight=style.backgroundColor;const holder=node?.nodeType===1?node:node?.parentElement;const dir=holder?.closest?.('[dir]')?.getAttribute('dir');if(dir)out.direction=dir==='ltr'?'ltr':'rtl';const lang=holder?.closest?.('[lang]')?.getAttribute('lang');if(lang)out.language=lang;const link=holder?.closest?.('a[href]')?.getAttribute('href');if(link)out.href=link;return out};
const collectRuns=root=>{const runs=[],walker=document.createTreeWalker(root,NodeFilter.SHOW_TEXT);let n;while(n=walker.nextNode()){const text=normalizeFa(n.nodeValue||'');if(!text)continue;const style=styleFromElement(n.parentElement),last=runs[runs.length-1];if(last&&JSON.stringify({...last,text:''})===JSON.stringify({...style,text:''}))last.text+=text;else runs.push({id:uid(),text,...style})}return runs.length?runs:[{id:uid(),text:''}]};
const runsText=runs=>(runs||[]).map(r=>r.text||'').join('');
const runsToHtml=runs=>{let html='';for(const run of(runs||[])){let text=escapeHtml(run.text||'');const attrs=['data-run-id="'+escapeHtml(run.id||uid())+'"'],styles=[];if(run.direction)attrs.push('dir="'+escapeHtml(run.direction)+'"');if(run.language)attrs.push('lang="'+escapeHtml(run.language)+'"');if(run.href)attrs.push('href="'+escapeHtml(run.href)+'"');if(run.fontFamily)styles.push('font-family:'+escapeHtml(run.fontFamily));if(run.fontSize)styles.push('font-size:'+escapeHtml(run.fontSize));if(run.color)styles.push('color:'+escapeHtml(run.color));if(run.highlight)styles.push('background-color:'+escapeHtml(run.highlight));if(styles)attrs.push('style="'+styles.join(';')+'"');if(run.href)text='<a '+attrs.join(' ')+'>'+text+'</a>';else if(attrs.length)text='<span '+attrs.join(' ')+'>'+text+'</span>';if(run.strike)text='<s>'+text+'</s>';if(run.underline)text='<u>'+text+'</u>';if(run.italic)text='<em>'+text+'</em>';if(run.bold)text='<strong>'+text+'</strong>';html+=text}return html||'<br>'};
const blockToHtml=b=>{const type=b.type||'paragraph';if(type==='page_break')return '<div class="farast-page-break" data-block-id="'+escapeHtml(b.id)+'" data-page-break="true" role="separator"></div>';if(type==='divider')return '<hr data-block-id="'+escapeHtml(b.id)+'">';if(type==='image'){const resource=(state.model?.resources||[]).find(r=>r.id===b.resourceId);const src=resource?.source||b.resourceId||'';return '<p data-block-id="'+escapeHtml(b.id)+'"><img data-resource-id="'+escapeHtml(b.resourceId||'')+'" src="'+escapeHtml(src)+'" alt="'+escapeHtml(b.alt||'')+'"'+(b.width?' width="'+Number(b.width)+'"':'')+(b.height?' height="'+Number(b.height)+'"':'')+'></p>';}if(type==='table'){let h='<table data-block-id="'+escapeHtml(b.id)+'"><tbody>';for(const row of(b.rows||[])){h+='<tr>';for(const cell of(row.cells||[]))h+='<td data-cell-id="'+escapeHtml(cell.id||uid())+'"'+(cell.rowSpan>1?' rowspan="'+Number(cell.rowSpan)+'"':'')+(cell.colSpan>1?' colspan="'+Number(cell.colSpan)+'"':'')+'>'+runsToHtml(cell.runs||[])+'</td>';h+='</tr>'}return h+'</tbody></table>'}if(type==='list'){const tag=b.ordered?'ol':'ul';return '<'+tag+' data-block-id="'+escapeHtml(b.id)+'">'+(b.items||[]).map(item=>'<li data-item-id="'+escapeHtml(item.id||uid())+'" style="margin-inline-start:'+((Number(item.level)||0)*24)+'px">'+runsToHtml(item.runs||[])+'</li>').join('')+'</'+tag+'>'}const tag=type==='heading'?'h'+Math.max(1,Math.min(6,Number(b.level||2))):type==='quote'?'blockquote':'p';const blockStyles=[];if(b.alignment)blockStyles.push('text-align:'+escapeHtml(b.alignment));if(b.lineHeight)blockStyles.push('line-height:'+escapeHtml(b.lineHeight));if(b.paragraphSpacing)blockStyles.push('margin-bottom:'+escapeHtml(b.paragraphSpacing)+'px');if(b.indent)blockStyles.push('margin-inline-start:'+(Number(b.indent)*32)+'px');return '<'+tag+' data-block-id="'+escapeHtml(b.id)+'"'+(b.direction?' dir="'+escapeHtml(b.direction)+'"':'')+(blockStyles.length?' style="'+blockStyles.join(';')+'"':'')+'>'+runsToHtml(b.runs||[])+'</'+tag+'>'};
const makeBlock=node=>{const tag=node.tagName?.toLowerCase()||'p',imageNode=tag==='img'?node:node.querySelector?.('img[data-resource-id],img'),type=tag.match(/^h[1-6]$/)?'heading':tag==='blockquote'?'quote':tag==='table'?'table':imageNode?'image':tag==='hr'?'divider':(tag==='ul'||tag==='ol')?'list':tag==='li'?'list_item':'paragraph',block={id:node.dataset.blockId||uid(),type};if(type==='heading')block.level=Number(tag.slice(1));if(['paragraph','heading','quote','list_item'].includes(type)){const st=node.style||{};const dir=node.getAttribute('dir');if(dir)block.direction=dir==='ltr'?'ltr':'rtl';if(st.textAlign)block.alignment=st.textAlign;if(st.lineHeight)block.lineHeight=st.lineHeight;if(st.marginBottom)block.paragraphSpacing=parseInt(st.marginBottom,10)||0;if(st.marginInlineStart)block.indent=Math.max(0,Math.round((parseInt(st.marginInlineStart,10)||0)/32));}if(type==='list'){block.ordered=tag==='ol';block.items=[...node.querySelectorAll(':scope > li')].map(li=>({id:li.dataset.itemId||uid(),level:Math.max(0,Math.min(8,Math.round((parseInt(li.style.marginInlineStart||'0',10)||0)/24))),runs:collectRuns(li)}))}else if(type==='table'){block.rows=[...node.querySelectorAll(':scope > tbody > tr')].map(tr=>({cells:[...tr.children].map(td=>({id:td.dataset.cellId||td.dataset.blockCellId||uid(),rowSpan:Number(td.rowSpan||1),colSpan:Number(td.colSpan||1),runs:collectRuns(td)}))}))}else if(type==='image'){const img=imageNode;block.resourceId=img?.dataset.resourceId||img?.getAttribute('src')||'';block.width=Number(img?.getAttribute('width')||0);block.height=Number(img?.getAttribute('height')||0);block.alt=img?.getAttribute('alt')||'';block.alignment='center';block.wrapping='inline'}else if(type!=='page_break'&&type!=='divider')block.runs=collectRuns(node);return block};
const normalizeModel=()=>{if(!state.model)state.model={schema:3,type:'document',id:uid(),title:$('#docTitle')?.value||'سند جدید',language:'fa',direction:state.pageSettings.direction,settings:{...state.pageSettings},sections:[{id:'section-1',settings:{},header:{blocks:[]},footer:{blocks:[]},blocks:[],footnotes:[]}],comments:[],reviewChanges:[],review:[],bookmarks:[],resources:[],fields:[]};state.model.schema=3;state.model.type='document';state.model.direction=state.model.direction==='ltr'?'ltr':'rtl';state.model.settings={...state.pageSettings,...(state.model.settings||{})};if(!Array.isArray(state.model.sections)||!state.model.sections.length)state.model.sections=[{id:'section-1',settings:{},header:{blocks:[]},footer:{blocks:[]},blocks:[],footnotes:[]}];const s=state.model.sections[0];s.blocks=Array.isArray(s.blocks)?s.blocks:[];if(!s.blocks.length)s.blocks=[{id:uid(),type:'paragraph',runs:[{id:uid(),text:''}]}];s.settings=s.settings||{};s.header=s.header||{blocks:[]};s.footer=s.footer||{blocks:[]};s.footnotes=s.footnotes||[];state.comments=Array.isArray(state.model.comments)?state.model.comments:[];state.review=Array.isArray(state.model.reviewChanges)?state.model.reviewChanges:(Array.isArray(state.model.review)?state.model.review:[]);state.model.reviewChanges=state.review;state.model.review=state.review;state.model.comments=state.comments;state.model.bookmarks=Array.isArray(state.model.bookmarks)?state.model.bookmarks:[];state.model.resources=Array.isArray(state.model.resources)?state.model.resources:[];state.model.fields=Array.isArray(state.model.fields)?state.model.fields:[];ensureStableIds(state.model);const invariantErrors=validateModel(state.model);if(invariantErrors.length)throw new Error('مدل سند نامعتبر است: '+invariantErrors.slice(0,3).join('، '));return state.model};
const ensureStableIds=model=>{
  const seen=new Set(),stable=(value,prefix)=>{let id=typeof value==='string'&&value.trim()?value:uid();if(seen.has(id))id=prefix+'-'+uid();seen.add(id);return id};
  model.id=stable(model.id,'doc');
  for(const section of model.sections||[]){section.id=stable(section.id,'section');for(const area of [section.header,section.footer])for(const b of area?.blocks||[]){b.id=stable(b.id,'block');for(const r of b.runs||[])r.id=stable(r.id,'run')}for(const b of section.blocks||[]){b.id=stable(b.id,'block');for(const r of b.runs||[])r.id=stable(r.id,'run');for(const item of b.items||[]){item.id=stable(item.id,'item');for(const r of item.runs||[])r.id=stable(r.id,'run')}for(const row of b.rows||[])for(const cell of row.cells||[]){cell.id=stable(cell.id,'cell');for(const r of cell.runs||[])r.id=stable(r.id,'run')}}}
  for(const x of model.resources||[])x.id=stable(x.id,'resource');for(const x of model.comments||[])x.id=stable(x.id,'comment');for(const x of model.bookmarks||[])x.id=stable(x.id,'bookmark');for(const x of model.fields||[])x.id=stable(x.id,'field');return model;
};
const validateModel=model=>{const errors=[],ids=new Set(),visit=(id,type)=>{if(!id||ids.has(id))errors.push('duplicate.'+type+':'+String(id));else ids.add(id)};if(!model||model.type!=='document')errors.push('document.type');if(!Array.isArray(model?.sections)||!model.sections.length)errors.push('document.sections');for(const section of model?.sections||[])for(const b of section.blocks||[]){visit(b.id,'block');for(const r of b.runs||[])visit(r.id,'run');for(const item of b.items||[]){visit(item.id,'item');for(const r of item.runs||[])visit(r.id,'run')}for(const row of b.rows||[])for(const cell of row.cells||[]){visit(cell.id,'cell');for(const r of cell.runs||[])visit(r.id,'run')}}return errors};
const transactionEffects=(before,after)=>{const a=Object.fromEntries((before?.sections||[]).flatMap(s=>s.blocks||[]).map(b=>[b.id,JSON.stringify(b)])),b=Object.fromEntries((after?.sections||[]).flatMap(s=>s.blocks||[]).map(x=>[x.id,JSON.stringify(x)]));const changed=[...new Set([...Object.keys(a),...Object.keys(b)])].filter(id=>a[id]!==b[id]);return{changedBlockIds:changed,beforeBlocks:Object.keys(a).length,afterBlocks:Object.keys(b).length,beforeCharacters:before?.stats?.characters||0,afterCharacters:after?.stats?.characters||0,changedBlockCount:changed.length}};
const recordTransaction=tx=>{state.transactionSeq+=1;state.localRevision+=1;const item={id:tx.id||uid(),actor:tx.actor||'user',source:tx.source||'user',command:tx.command||'Unknown',input:tx.input??null,precondition:tx.precondition||null,beforeRevision:tx.beforeRevision??state.localRevision-1,afterRevision:state.localRevision,effects:tx.effects||{},timestamp:tx.timestamp||new Date().toISOString(),provenance:tx.provenance||{application:'farast-word-processor',kernel:'editor-core'}};state.transactions.push(item);if(state.transactions.length>200)state.transactions.shift();return item};
const captureModel=()=>{normalizeModel();const plain=normalizeFa(state.model.sections.flatMap(s=>s.blocks||[]).map(b=>b.type==='table'?(b.rows||[]).flatMap(r=>r.cells||[]).map(cell=>runsText(cell.runs)).join(' '):b.type==='list'?(b.items||[]).map(i=>runsText(i.runs)).join(' '):runsText(b.runs)).join('\n'));state.model.plain_text=plain;state.model.stats={words:plain.trim()?plain.trim().split(/\s+/u).length:0,characters:plain.length};return state.model};
const syncEditorFromDom=ed=>{const model=normalizeModel();const localNodes=[...(ed?.children||[])].filter(n=>n.nodeType===1);const oldIds=[...new Set(localNodes.map(n=>n.dataset.layoutSourceId||n.dataset.blockId||'').filter(Boolean))];const globalFragments=[...(document.querySelectorAll?.('#pagesViewport .farast-editor > [data-layout-fragment="1"][data-layout-source-id]')||[])];const mergeFragment=id=>{const nodes=globalFragments.filter(n=>(n.dataset.layoutSourceId||'')===id);if(!nodes.length)return null;let merged=null;for(const node of nodes){const parsedBlock=makeBlock(node);if(!merged){merged=parsedBlock;merged.id=id;continue}if(merged.type===parsedBlock.type){if(parsedBlock.type==='table')merged.rows=[...(merged.rows||[]),...(parsedBlock.rows||[])];else if(parsedBlock.type==='list')merged.items=[...(merged.items||[]),...(parsedBlock.items||[])];else if(Array.isArray(parsedBlock.runs))merged.runs=[...(merged.runs||[]),...(parsedBlock.runs||[]) ]}}return merged};const parsed=[];const seen=new Set();for(const node of localNodes){const sourceId=node.dataset.layoutSourceId||'';if(node.dataset.layoutFragment==='1'&&sourceId){if(seen.has(sourceId))continue;seen.add(sourceId);const merged=mergeFragment(sourceId);if(merged)parsed.push(merged)}else parsed.push(makeBlock(node))}const directText=[...(ed?.childNodes||[])].filter(n=>n.nodeType===3).map(n=>normalizeFa(n.nodeValue||'')).join('');if(directText.trim()){const holder=document.createElement('div');holder.textContent=directText;const directRuns=collectRuns(holder);if(parsed.length&&parsed[0].type!=='page_break')parsed[0].runs=[...directRuns,...(parsed[0].runs||[])].filter(r=>r.text!=='');else if(!parsed.length)parsed.push({id:oldIds[0]||uid(),type:'paragraph',runs:directRuns})}if(!parsed.length)return;if(!oldIds.length){if(model.sections[0].blocks.length===1){model.sections[0].blocks=parsed;captureModel();return parsed}return}const indexes=oldIds.map(id=>model.sections[0].blocks.findIndex(b=>b.id===id)).filter(i=>i>=0);if(!indexes.length){if(model.sections[0].blocks.length===1){model.sections[0].blocks=parsed;captureModel();return parsed}return}const start=Math.min(...indexes),end=Math.max(...indexes);model.sections[0].blocks.splice(start,end-start+1,...parsed);captureModel();return parsed};const syncBlockFromDom=el=>syncEditorFromDom(el?.closest?.('.farast-editor'));const patchFocusedEditor=preserve=>{
 const active=document.activeElement?.closest?.('.farast-editor');if(!active)return false;
 const ids=(active.dataset.blockIds||'').split(',').filter(Boolean);
 const blocks=state.model?.sections?.flatMap(s=>s.blocks||[])||[];
 const wanted=ids.map(id=>blocks.find(b=>b.id===id)).filter(Boolean);if(!wanted.length)return false;
 const holder=document.createElement('div');holder.innerHTML=wanted.map(blockToHtml).join('');
 active.replaceChildren(...holder.childNodes);active.dataset.blockIds=wanted.map(b=>b.id).join(',');
 if(preserve)restoreSelection(preserve);return true;
};

const pageMetrics=()=>{
  const sizes={A4:[794,1123],A5:[560,794],Letter:[816,1056]};
  const key=state.pageSettings.paper==='A5'?'A5':state.pageSettings.paper==='Letter'?'Letter':'A4';
  let [w,h]=sizes[key];
  if(state.pageSettings.orientation==='landscape')[w,h]=[h,w];
  return {w,h};
};

let layoutTimer=null,layoutPending=null;
const editorFocusActive=()=>{const active=document.activeElement?.closest?.('.farast-editor');if(active)return true;const anchor=document.getSelection?.()?.anchorNode;return !!anchor?.parentElement?.closest?.('.farast-editor')};
const flushLayout=(force=false)=>{if(!force&&editorFocusActive()){state.layoutDirty=true;state.rendering=false;return}if(layoutTimer){clearTimeout(layoutTimer);layoutTimer=null}state.rendering=true;const p=layoutPending||{};layoutPending=null;const vp=$('#pagesViewport');if(!vp){state.rendering=false;return}try{window.FarastDocumentLayout?.render?.({viewport:vp,model:state.model,settings:state.pageSettings,blocks:state.model?.sections?.[0]?.blocks||[],blockToHtml,preserveSelection:p.preserve,restoreSelection,nf})}finally{state.rendering=false;state.layoutDirty=false}};
const renderPages=(blocks=state.model?.sections?.[0]?.blocks||[],preserve=state.selection)=>{
 layoutPending={preserve};if(patchFocusedEditor(preserve)){state.layoutDirty=true;state.rendering=false;return}
 if(layoutTimer)clearTimeout(layoutTimer);layoutTimer=setTimeout(()=>flushLayout(false),300);
};
document.addEventListener('focusout',event=>{if(event.target?.closest?.('.farast-editor'))setTimeout(()=>{if(layoutPending)flushLayout(false)},0)});
const htmlSnapshot=()=>{captureModel();return state.model.sections.flatMap(s=>s.blocks||[]).map(blockToHtml).join('')};
const commitHistory=(before,after,label='ویرایش',tx=null)=>{if(sameModel(before,after))return;state.history=state.history.slice(0,state.historyIndex+1);state.history.push({before:cloneModel(before),after:cloneModel(after),label,at:Date.now(),transaction:tx,semantic:true});if(state.history.length>100)state.history.shift();state.historyIndex=state.history.length-1};
const transaction=(label,fn,{render=true,preserveSelection=true,recordHistory=true,source='user',actor='user',command=label,input=null,provenance=null}={})=>{normalizeModel();const before=cloneModel(state.model),beforeRevision=state.localRevision;let result;try{result=fn(state.model);captureModel();const errors=validateModel(state.model);if(errors.length)throw new Error('مدل سند نامعتبر است: '+errors.slice(0,3).join('، '));}catch(error){state.model=before;normalizeModel();captureModel();state.selection=state.lastSelection||state.selection;throw error}const after=cloneModel(state.model);if(sameModel(before,after))return state.model;const tx=recordTransaction({actor,source,command,input,precondition:{documentId:state.documentId,localRevision:beforeRevision,serverRevision:state.revision},beforeRevision,effects:transactionEffects(before,after),provenance:{application:'farast-word-processor',kernel:'editor-core',...(provenance||{})}});if(recordHistory)commitHistory(before,after,label,tx);state.dirty=true;if(render)renderPages(state.model.sections[0].blocks,preserveSelection?state.selection:null);scheduleSave();updateStats();return result??state.model};
const mutate=(label,fn)=>transaction(label,fn);const applyModel=model=>{state.model=cloneModel(model);normalizeModel();captureModel();renderPages(state.model.sections[0].blocks,state.selection)};
const replaceCurrentModel=model=>{for(const key of Object.keys(state.model||{}))delete state.model[key];Object.assign(state.model,cloneModel(model))};
const recordRemoteTransaction=(tx={})=>{const item={id:tx.id||uid(),actor:tx.actor||'server',source:tx.source||'remote',command:tx.command||'RemoteApply',input:tx.input??null,precondition:tx.precondition||null,beforeRevision:tx.beforeRevision??state.revision,afterRevision:tx.afterRevision??state.revision,effects:tx.effects||{},timestamp:tx.timestamp||new Date().toISOString(),provenance:{application:'farast-word-processor',kernel:'editor-core',remote:true,...(tx.provenance||{})}};state.transactions.push(item);if(state.transactions.length>200)state.transactions.shift();return item};
const applyRemoteModel=(model,{source='remote',preserveSelection=null,command='RemoteApply',transactionId=null,provenance=null,effects=null}={})=>{if(!model)return false;const previous=cloneModel(state.model);state.model=cloneModel(model);normalizeModel();captureModel();state.lastCommittedModel=cloneModel(state.model);state.dirty=false;state.localRevision=Math.max(state.localRevision,Number(state.revision||0));const changed=!sameModel(previous,state.model);if(changed&&source!=='remote'){const remoteTx=recordRemoteTransaction({id:transactionId,source,command,afterRevision:state.revision,effects:effects||{remoteModelApplied:true},provenance});if(source==='voice'&&command==='InsertText')commitHistory(previous,state.model,'درج متن صوتی',remoteTx)}renderPages(state.model.sections[0].blocks,preserveSelection||state.selection);setTimeout(()=>flushLayout(true),0);setStatus(source==='voice'?'تغییر صوتی اعمال شد':'تغییر هم‌زمان اعمال شد','ok');updateStats();return changed};
const undo=()=>{if(state.historyIndex<0)return;const e=state.history[state.historyIndex];transaction('واگرد',()=>replaceCurrentModel(e.before),{command:'Undo',input:{targetTransactionId:e.transaction?.id||null},recordHistory:false,provenance:{historyAction:'undo'}});state.historyIndex-=1;toast('واگرد انجام شد')};
const redo=()=>{if(state.historyIndex>=state.history.length-1)return;const e=state.history[state.historyIndex+1];transaction('انجام دوباره',()=>replaceCurrentModel(e.after),{command:'Redo',input:{targetTransactionId:e.transaction?.id||null},recordHistory:false,provenance:{historyAction:'redo'}});state.historyIndex+=1;toast('تغییر دوباره اعمال شد')};
const splitRuns=(runs,at)=>{const out=[];let pos=0;for(const run of runs||[]){const t=run.text||'',next=pos+t.length;if(at>pos&&at<next){out.push({...run,id:uid(),text:t.slice(0,at-pos)},{...run,id:uid(),text:t.slice(at-pos)})}else out.push({...run});pos=next}return out};
const formatRuns=(runs,start,end,patch)=>{let out=splitRuns(splitRuns(runs,start),end),pos=0;out=out.map(run=>{const len=(run.text||'').length,hit=pos<end&&pos+len>start,next=hit?{...run,id:run.id||uid(),...patch}:run;pos+=len;return next}).filter(r=>r.text!=='');return out.length?out:[{id:uid(),text:''}]};
const selectionRange=()=>{
  const raw=getSelectionInfo(),stored=state.lastSelection||state.selection;
  let candidate=raw?.anchor?raw:(stored?.anchor||stored?.start?stored:null);
  const normalizeCandidate=source=>{
    if(!source)return null;
    const backward=source.direction==='backward';
    return normalizeDocumentRange({
      anchor:source.anchor||(backward?source.end:source.start),
      focus:source.focus||(backward?source.start:(source.end||source.start)),
      direction:source.direction
    });
  };
  let normalized=normalizeCandidate(candidate);
  if(!normalized){
    const active=document.activeElement?.closest?.('.farast-editor');
    if(!active)return null;
    const blocks=state.model?.sections?.flatMap(section=>section.blocks||[])||[];
    const ids=(active.dataset.blockIds||'').split(',').filter(Boolean);
    const target=ids.map(id=>blocks.find(block=>block.id===id)).filter(Boolean).pop()||blocks[blocks.length-1];
    if(!target?.id)return null;
    const section=(state.model?.sections||[]).find(entry=>(entry.blocks||[]).some(block=>block.id===target.id));
    const position={sectionId:section?.id,blockId:target.id,offset:runsText(target.runs||[]).length,offsetUnit:editorOffsetUnit};
    candidate={anchor:position,focus:position,text:''};
    normalized=normalizeCandidate(candidate);
  }
  if(!normalized)return null;
  const result={
    ...candidate,
    ...normalized,
    blockId:normalized.start.blockId,
    startOffset:normalized.start.offset,
    endOffset:normalized.end.offset,
    text:candidate?.text||''
  };
  if(normalized.start.itemId&&normalized.start.itemId===normalized.end.itemId)result.itemId=normalized.start.itemId;
  else delete result.itemId;
  if(normalized.start.cellId&&normalized.start.cellId===normalized.end.cellId)result.cellId=normalized.start.cellId;
  else delete result.cellId;
  state.selection=result;
  return result;
};
const mutateSelectedRuns=(label,patch,explicitRange=null)=>{const sel=explicitRange||selectionRange();if(!sel)return toast('ابتدا متن موردنظر را انتخاب کنید.','error');transaction(label,model=>{const blocks=model.sections[0].blocks||[];const apply=(runs,start,end)=>{if(end>start)return formatRuns(runs,start,end,patch);return runs};if(sel.cellId){const b=blocks.find(x=>x.id===sel.start.blockId),cell=b?.rows?.flatMap(r=>r.cells||[]).find(x=>x.id===sel.cellId);if(cell)cell.runs=apply(cell.runs||[],sel.start.offset,sel.end.offset);return}if(sel.itemId){const b=blocks.find(x=>x.id===sel.start.blockId),item=b?.items?.find(x=>x.id===sel.itemId);if(item)item.runs=apply(item.runs||[],sel.start.offset,sel.end.offset);return}let si=blocks.findIndex(b=>b.id===sel.start.blockId),ei=blocks.findIndex(b=>b.id===sel.end.blockId);if(si<0&&ei<0&&sel.text){si=0;ei=blocks.length-1}else{if(si<0)si=0;if(ei<0)ei=blocks.length-1}for(let bi=si;bi<=ei;bi++){const b=blocks[bi];if(!b.runs)continue;const start=bi===si?Math.max(0,Number(sel.start.offset||0)):0,end=bi===ei?Math.min(runsText(b.runs).length,Number(sel.end.offset||0)):runsText(b.runs).length;b.runs=apply(b.runs,start,end)}},{command:'FormatText',input:{patch,range:{start:sel.start,end:sel.end}}})};
const runStyleAt=(runs,offset)=>{let pos=0,last=runs?.[0]||{id:uid(),text:''};for(const run of runs||[]){const len=(run.text||'').length;if(offset<=pos+len)return run;pos+=len;last=run}return last};
const sliceRuns=(runs,start,end)=>{const out=[];let pos=0;for(const run of runs||[]){const t=run.text||'',next=pos+t.length,a=Math.max(start-pos,0),b=Math.min(end-pos,t.length);if(b>a)out.push({...run,id:uid(),text:t.slice(a,b)});pos=next;if(pos>=end)break}return out};
const replaceRunsRange=(runs,start,end,text)=>{const before=sliceRuns(runs,0,start),after=sliceRuns(runs,end,runsText(runs).length),inherit=runStyleAt(runs,start),inserted=String(text??'')?[{...inherit,id:uid(),text:normalizeFa(String(text))}]:[],out=[...before,...inserted,...after].filter(r=>r.text!=='');return out.length?out:[{id:uid(),text:''}]};
const replaceSelectionText=(label,text,commandName=label,explicitSelection=null)=>{const sel=explicitSelection?.start?.blockId?explicitSelection:selectionRange();if(!sel)return false;transaction(label,model=>{const blocks=model.sections[0].blocks||[],si=blocks.findIndex(b=>b.id===sel.start.blockId),ei=blocks.findIndex(b=>b.id===sel.end.blockId);if(si<0||ei<0)return;const cellSelectionId=sel.cellId||sel.start?.cellId;if(cellSelectionId){const cell=(blocks[si].rows||[]).flatMap(r=>r.cells||[]).find(x=>x.id===cellSelectionId);if(!cell)return;cell.runs=replaceRunsRange(cell.runs||[],sel.start.offset,sel.end.offset,String(text));const next=sel.start.offset+String(text).length;state.selection={start:{blockId:sel.start.blockId,offset:next,cellId:sel.cellId},end:{blockId:sel.start.blockId,offset:next,cellId:sel.cellId},direction:'forward',affinity:'downstream',text:''};return}if(blocks[si].type==='list'&&sel.itemId){const item=(blocks[si].items||[]).find(x=>x.id===sel.itemId);if(item){item.runs=replaceRunsRange(item.runs||[],sel.start.offset,sel.end.offset,String(text));const next=sel.start.offset+String(text).length;state.selection={start:{blockId:sel.start.blockId,offset:next,itemId:sel.itemId},end:{blockId:sel.start.blockId,offset:next,itemId:sel.itemId},direction:'forward',affinity:'downstream',text:''};return}}const first=blocks[si],last=blocks[ei];if(!first.runs||!last.runs)return;if(si===ei){first.runs=replaceRunsRange(first.runs,sel.start.offset,sel.end.offset,String(text));const next=sel.start.offset+String(text).length;state.selection={start:{blockId:first.id,offset:next},end:{blockId:first.id,offset:next},direction:'forward',affinity:'downstream',text:''};return}const prefix=sliceRuns(first.runs,0,sel.start.offset),suffix=sliceRuns(last.runs,sel.end.offset,runsText(last.runs).length),inherit=runStyleAt(first.runs,sel.start.offset);first.runs=[...prefix,...(String(text)?[{...inherit,id:uid(),text:normalizeFa(String(text))}]:[]),...suffix];if(!first.runs.length)first.runs=[{id:uid(),text:''}];blocks.splice(si+1,ei-si);const next=sel.start.offset+String(text).length;state.selection={start:{blockId:first.id,offset:next},end:{blockId:first.id,offset:next},direction:'forward',affinity:'downstream',text:''}},{command:commandName,input:{text:String(text??''),range:{start:sel.start,end:sel.end}}});return true};
const insertTextAtSelection=(text,label='ورود متن',commandName='InsertText',explicitSelection=null)=>replaceSelectionText(label,normalizeFa(text),commandName,explicitSelection);
const mergeParagraph=backward=>{const sel=selectionRange();if(!sel)return false;return transaction('ادغام پاراگراف',model=>{const blocks=model.sections[0].blocks||[],idx=blocks.findIndex(b=>b.id===sel.start.blockId),target=backward?idx-1:idx+1;if(idx<0||target<0||target>=blocks.length)return;const a=blocks[backward?target:idx],b=blocks[backward?idx:target];if(!['paragraph','heading','quote'].includes(a.type)||a.type!==b.type)return;const offset=runsText(a.runs||[]).length;a.runs=[...(a.runs||[]),...(b.runs||[])];blocks.splice(backward?idx:target,1);state.selection={start:{blockId:a.id,offset:backward?offset:sel.start.offset},end:{blockId:a.id,offset:backward?offset:sel.start.offset},direction:'forward',affinity:'downstream',text:''}},{command:'MergeParagraph',input:{direction:backward?'backward':'forward',position:sel.start}})};
const deleteSelection=backward=>{const sel=selectionRange();if(!sel)return false;if(sel.start.offset!==sel.end.offset||sel.start.blockId!==sel.end.blockId||sel.cellId||sel.itemId)return replaceSelectionText('حذف','', 'DeleteRange');const b=state.model?.sections?.[0]?.blocks?.find(x=>x.id===sel.start.blockId);if(!b||!b.runs)return false;const value=runsText(b.runs),o=Math.max(0,Math.min(value.length,Number(sel.start.offset)||0));if(backward&&o===0)return mergeParagraph(true);if(!backward&&o===value.length)return mergeParagraph(false);const chars=backward?Array.from(value.slice(0,o)):Array.from(value.slice(o)),n=chars.length?(backward?chars[chars.length-1]:chars[0]).length:0;state.selection={start:{blockId:b.id,offset:backward?o-n:o},end:{blockId:b.id,offset:backward?o:o+n},direction:'forward',affinity:'downstream',text:''};return replaceSelectionText('حذف','', 'DeleteRange')};
const splitParagraph=()=>{const sel=selectionRange();if(!sel)return false;return transaction('شکستن پاراگراف',model=>{const blocks=model.sections[0].blocks||[],idx=blocks.findIndex(b=>b.id===sel.start.blockId);if(idx<0)return;const b=blocks[idx];if(b.type==='list'&&sel.start.itemId){const item=(b.items||[]).find(x=>x.id===sel.start.itemId);if(item){const text=runsText(item.runs||[]),left=sliceRuns(item.runs||[],0,sel.start.offset),right=sliceRuns(item.runs||[],sel.start.offset,text.length);item.runs=left.length?left:[{id:uid(),text:''}];const ni={id:uid(),level:item.level||0,runs:right.length?right:[{id:uid(),text:''}]};b.items.splice(b.items.indexOf(item)+1,0,ni);state.selection={start:{blockId:b.id,offset:0,itemId:ni.id},end:{blockId:b.id,offset:0,itemId:ni.id},direction:'forward',affinity:'downstream',text:''};return}}const text=runsText(b.runs||[]),left=sliceRuns(b.runs||[],0,sel.start.offset),right=sliceRuns(b.runs||[],sel.start.offset,text.length),next={...b,id:uid(),runs:right.length?right:[{id:uid(),text:''}]};delete next.html;b.runs=left.length?left:[{id:uid(),text:''}];blocks.splice(idx+1,0,next);state.selection={start:{blockId:next.id,offset:0},end:{blockId:next.id,offset:0},direction:'forward',affinity:'downstream',text:''}},{command:'SplitParagraph',input:{position:sel.start}})};
const wrapSelection=tag=>{const map={strong:{bold:true},em:{italic:true},u:{underline:true},s:{strike:true}};if(map[tag])return mutateSelectedRuns(tag,map[tag]);toast('این قالب برای انتخاب فعلی در دسترس نیست.','error')};
const setStyle=(name,value)=>{const map={fontFamily:{fontFamily:value},fontSize:{fontSize:value},color:{color:value},backgroundColor:{highlight:value},direction:{direction:value}};return mutateSelectedRuns(name,map[name]||{})};
const changeIndent=delta=>{const sel=selectionRange();if(!sel)return;transaction(delta>0?'تورفتگی':'کاهش تورفتگی',model=>{const b=model.sections[0].blocks.find(x=>x.id===sel.start.blockId);if(b)b.indent=Math.max(0,Math.min(12,Number(b.indent||0)+delta))},{command:delta>0?'IncreaseIndent':'DecreaseIndent',input:{delta}})};
const toggleList=ordered=>{const sel=selectionRange();if(!sel)return false;return transaction(ordered?'فهرست شماره‌دار':'فهرست نشانه‌دار',model=>{const blocks=model.sections[0].blocks||[];let si=blocks.findIndex(b=>b.id===sel.start.blockId),ei=blocks.findIndex(b=>b.id===sel.end.blockId);if(si<0)si=0;if(ei<0)ei=si;if(ei<si)[si,ei]=[ei,si];const selected=blocks.slice(si,ei+1),replacement=[];let pending=[];let firstList=null;const flush=()=>{if(!pending.length)return;const list={id:uid(),type:'list',ordered:!!ordered,direction:pending.find(b=>b.direction)?.direction||'rtl',items:pending.flatMap(b=>b.type==='list'?(b.items||[]).map(item=>({...item,id:item.id||uid(),level:Math.max(0,Math.min(8,Number(item.level)||0)),runs:(item.runs||[]).map(r=>({...r,id:r.id||uid()}))})):[{id:uid(),level:0,runs:(b.runs||[{id:uid(),text:''}]).map(r=>({...r,id:r.id||uid()}))}])};replacement.push(list);if(!firstList)firstList=list;pending=[]};for(const b of selected){if(b.type==='list'||['paragraph','heading','quote'].includes(b.type))pending.push(b);else{flush();replacement.push(b)}}flush();if(!replacement.length)return;blocks.splice(si,selected.length,...replacement);if(firstList?.items?.[0]){const item=firstList.items[0];state.selection={start:{blockId:firstList.id,offset:0,itemId:item.id},end:{blockId:firstList.id,offset:runsText(item.runs||[]).length,itemId:item.id},direction:'forward',affinity:'downstream',text:runsText(item.runs||[])}}},{command:ordered?'SetOrderedList':'SetUnorderedList',input:{ordered:!!ordered,range:{start:sel.start,end:sel.end}}})};
const indentListItem=(delta,explicit=null)=>{const sel=explicit?.blockId&&explicit?.itemId?{start:{blockId:explicit.blockId,itemId:explicit.itemId,offset:Math.max(0,Number(explicit.offset||0))},end:{blockId:explicit.blockId,itemId:explicit.itemId,offset:Math.max(0,Number(explicit.offset||0))}}:selectionRange();if(!sel?.start?.itemId)return false;return transaction(delta>0?'افزایش تورفتگی فهرست':'کاهش تورفتگی فهرست',model=>{const b=model.sections[0].blocks.find(x=>x.id===sel.start.blockId);if(!b||b.type!=='list')return;const item=b.items?.find(x=>x.id===sel.start.itemId);if(!item)return;item.level=Math.max(0,Math.min(8,(Number(item.level)||0)+delta));},{command:delta>0?'IncreaseListIndent':'DecreaseListIndent',input:{delta,position:sel.start}})};
const blockStyle=tag=>{const sel=selectionRange();if(!sel)return;transaction('سبک پاراگراف',model=>{const b=model.sections[0].blocks.find(x=>x.id===sel.start.blockId);if(!b)return;if(/^h[1-6]$/.test(tag)){b.type='heading';b.level=Number(tag.slice(1))}else if(tag==='blockquote')b.type='quote';else b.type='paragraph'})};
const align=v=>{const sel=selectionRange();if(!sel)return;transaction('تراز',model=>{const b=model.sections[0].blocks.find(x=>x.id===sel.start.blockId);if(b)b.alignment=v},{command:'SetParagraphAlignment',input:{alignment:v,position:sel.start}})};
const setBlockDirection=v=>{const sel=selectionRange();if(!sel)return;transaction('جهت',model=>{const b=model.sections[0].blocks.find(x=>x.id===sel.start.blockId);if(b)b.direction=v;},{command:'SetDirection',input:{direction:v,position:sel.start}})};
const setDocumentDirection=direction=>transaction('جهت سند',model=>{const dir=direction==='ltr'?'ltr':'rtl';state.pageSettings.direction=dir;model.direction=dir;model.settings={...(model.settings||{}),direction:dir};},{command:'SetDocumentDirection',input:{direction}});
const insertHtml=html=>{const box=document.createElement('div');box.innerHTML=html||'<p><br></p>';const parsed=[...box.children].filter(n=>n.nodeType===1).map(n=>makeBlock(n));if(!parsed.length)return;const sel=selectionRange();transaction('درج',model=>{const blocks=model.sections[0].blocks||[];if(sel){const idx=blocks.findIndex(b=>b.id===sel.start.blockId);if(idx>=0)blocks.splice(idx+1,0,...parsed);else blocks.push(...parsed)}else blocks.push(...parsed)})};
const insertPageBreak=()=>{const sel=selectionRange();transaction('شکست صفحه',model=>{const blocks=model.sections[0].blocks||[],idx=sel?.start?.blockId?blocks.findIndex(b=>b.id===sel.start.blockId):-1,at=Math.max(0,idx+1),paragraph={id:uid(),type:'paragraph',runs:[{id:uid(),text:''}]};blocks.splice(at,0,{id:uid(),type:'page_break'},paragraph);state.selection={start:{blockId:paragraph.id,offset:0},end:{blockId:paragraph.id,offset:0},direction:'forward',affinity:'downstream',text:''}},{command:'InsertPageBreak',input:{position:sel?.start||null}})};
const table=()=>{const rows=Math.max(1,Math.min(20,Number(prompt('تعداد ردیف‌ها','3')||3))),cols=Math.max(1,Math.min(12,Number(prompt('تعداد ستون‌ها','3')||3)));const sel=selectionRange();transaction('درج جدول',model=>{const blocks=model.sections[0].blocks||[],tableBlock={id:uid(),type:'table',direction:'rtl',rows:Array.from({length:rows},()=>({id:uid(),cells:Array.from({length:cols},()=>({id:uid(),rowSpan:1,colSpan:1,runs:[{id:uid(),text:''}]}))}))};const idx=sel?.start?.blockId?blocks.findIndex(b=>b.id===sel.start.blockId):-1;blocks.splice(Math.max(0,idx+1),0,tableBlock);state.selection={start:{blockId:tableBlock.id,offset:0,cellId:tableBlock.rows[0].cells[0].id},end:{blockId:tableBlock.id,offset:0,cellId:tableBlock.rows[0].cells[0].id},direction:'forward',affinity:'downstream',text:''}},{command:'InsertTable',input:{rows,cols}});document.querySelector('.farast-editor')?.focus({preventScroll:true})};
const addTableRow=(explicit=null)=>{const sel=explicit?.blockId&&explicit?.cellId?{start:{blockId:explicit.blockId,cellId:explicit.cellId},end:{blockId:explicit.blockId,cellId:explicit.cellId}}:selectionRange();if(explicit?.blockId&&explicit?.cellId)state.selection={...sel,direction:'forward',affinity:'downstream',text:''};transaction('افزودن ردیف',m=>{const b=m.sections[0].blocks.find(x=>x.id===sel?.start?.blockId);if(!b||b.type!=='table')return;const width=b.rows?.[0]?.cells?.length||1;b.rows.push({id:uid(),cells:Array.from({length:width},()=>({id:uid(),rowSpan:1,colSpan:1,runs:[{id:uid(),text:''}]}))})},{command:'AddTableRow',preserveSelection:false});};
const removeTableRow=(explicit=null)=>{const sel=explicit?.blockId?{start:{blockId:explicit.blockId,cellId:explicit.cellId},end:{blockId:explicit.blockId,cellId:explicit.cellId}}:selectionRange();if(explicit?.blockId&&explicit?.cellId)state.selection={...sel,direction:'forward',affinity:'downstream',text:''};transaction('حذف ردیف',m=>{const b=m.sections[0].blocks.find(x=>x.id===sel?.start?.blockId);if(!b||b.type!=='table'||b.rows.length<=1)return;const row=Number.isInteger(explicit?.rowIndex)?b.rows[explicit.rowIndex]:b.rows.find(r=>(r.cells||[]).some(cell=>cell.id===sel.start.cellId))||b.rows[0];if(row)b.rows.splice(b.rows.indexOf(row),1)},{command:'RemoveTableRow',preserveSelection:false});};
const addTableColumn=(explicit=null)=>{const sel=explicit?.blockId?{start:{blockId:explicit.blockId,cellId:explicit.cellId},end:{blockId:explicit.blockId,cellId:explicit.cellId}}:selectionRange();if(explicit?.blockId)state.selection={...sel,direction:'forward',affinity:'downstream',text:''};transaction('افزودن ستون',m=>{const b=m.sections[0].blocks.find(x=>x.id===sel?.start?.blockId);if(!b||b.type!=='table')return;for(const row of b.rows||[])row.cells.push({id:uid(),rowSpan:1,colSpan:1,runs:[{id:uid(),text:''}]})},{command:'AddTableColumn',preserveSelection:false});};
const removeTableColumn=(explicit=null)=>{const sel=explicit?.blockId?{start:{blockId:explicit.blockId,cellId:explicit.cellId},end:{blockId:explicit.blockId,cellId:explicit.cellId}}:selectionRange();if(explicit?.blockId)state.selection={...sel,direction:'forward',affinity:'downstream',text:''};transaction('حذف ستون',m=>{const b=m.sections[0].blocks.find(x=>x.id===sel?.start?.blockId);if(!b||b.type!=='table')return;const selectedRow=(b.rows||[]).find(row=>(row.cells||[]).some(cell=>cell.id===sel.start.cellId));const idx=selectedRow?(selectedRow.cells||[]).findIndex(cell=>cell.id===sel.start.cellId):0;if(idx<0)return;for(const row of b.rows||[])if(row.cells.length>1)row.cells.splice(Math.min(idx,row.cells.length-1),1)},{command:'RemoveTableColumn',preserveSelection:false});};
const moveTableCell=delta=>{const sel=selectionRange();if(!sel?.cellId)return false;const b=state.model.sections[0].blocks.find(x=>x.id===sel.start.blockId);if(!b?.rows)return false;let r=-1,cidx=-1;for(let ri=0;ri<b.rows.length;ri++){const ci=(b.rows[ri].cells||[]).findIndex(x=>x.id===sel.cellId);if(ci>=0){r=ri;cidx=ci;break}}if(r<0)return false;let nr=r,nc=cidx;if(delta==='next'){if(nc+1<(b.rows[r].cells||[]).length)nc++;else if(r+1<b.rows.length){nr++;nc=0}}else if(delta==='prev'){if(nc>0)nc--;else if(r>0){nr--;nc=Math.max(0,(b.rows[nr].cells||[]).length-1)}}const cell=b.rows[nr]?.cells?.[nc];if(!cell)return false;state.selection={start:{blockId:b.id,offset:0,cellId:cell.id},end:{blockId:b.id,offset:0,cellId:cell.id},direction:'forward',affinity:'downstream',text:''};renderPages(state.model.sections[0].blocks,state.selection);return true};
const image=()=>$('#source').click();
const insertImageFile=async file=>{
  if(!file?.type?.startsWith('image/'))return;
  try{
    if(!state.documentId)await createDocument();
    const fd=new FormData();fd.append('document_id',String(state.documentId));fd.append('asset',file,file.name||'image');
    const uploaded=await api('/editor/assets',{method:'POST',body:fd});
    const resource=uploaded.resource;if(!resource?.id)throw new Error('ذخیره منبع تصویر ناموفق بود.');
    const sel=selectionRange();
    transaction('درج تصویر',model=>{
      model.resources=model.resources||[];model.resources.push(resource);
      const blocks=model.sections[0].blocks||[],idx=sel?.start?.blockId?blocks.findIndex(b=>b.id===sel.start.blockId):-1;
      const block={id:uid(),type:'image',resourceId:resource.id,alt:'تصویر سند',width:resource.width||0,height:resource.height||0,alignment:'center',wrapping:'inline'};
      if(idx>=0)blocks.splice(idx+1,0,block);else blocks.push(block);
      state.selection={start:{blockId:block.id,offset:0},end:{blockId:block.id,offset:0},direction:'forward',affinity:'downstream',text:''};
    },{command:'InsertImage',input:{resourceId:resource.id,mime:resource.mime,name:resource.name}});
  }catch(e){toast(e.message||'درج تصویر ناموفق بود.','error')}
};
const toolbar={home:[['clipboard','کلیپ‌بورد','copy','cut','paste','selectAll'],['history','تاریخچه','undo','redo'],['font','قلم','font','fontSize','bold','italic','underline','strike','color','highlight'],['paragraph','پاراگراف','rtl','ltr','right','center','left','justify','ul','ol','indent','outdent'],['styles','سبک‌ها','normal','h1','h2','h3','quote'],['edit','ویرایش','find','comment','voice']],insert:[['page','صفحه','pageBreak','blankPage'],['table','جدول','table'],['media','رسانه','image'],['link','پیوند','link'],['headers','سربرگ و پابرگ','header','footer','pageNumber']],layout:[['page','صفحه','paper','orientation','margin'],['direction','جهت پاراگراف','rtl','ltr'],['documentDirection','جهت سند','docRtl','docLtr'],['spacing','فاصله','lineHeight','paragraphSpacing']],design:[['design','طراحی','pageColor','border']],references:[['refs','مراجع','toc']],review:[['review','بازبینی','versions','comment']],view:[['view','نمایش','navigation','ai','zoomOut','zoomIn','print','fullscreen']],ai:[['assistant','هوش مصنوعی','aiPanel','aiProof','aiRewrite','aiShorten','aiSummarize','aiTranslate'],['ocr','OCR','source','ocr']]};
const syncActiveEditorModel=()=>{$$('.farast-editor').forEach(editor=>syncEditorFromDom(editor));};
const legacyCommand=()=>false;
const commandRegistry=new Map();
const command=(name,input)=>{const handler=commandRegistry.get(name);if(!handler){console.warn('[FARAST Editor Kernel] Unknown command:',name);return false}try{return handler(input)}catch(error){toast(error?.message||'اجرای فرمان ناموفق بود.','error');throw error}};
const registerCommands=()=>{const bind=(n,fn)=>commandRegistry.set(n,fn);
bind('InsertText',v=>{const inserted=v&&typeof v==='object'&&v.range?insertTextAtSelection(String(v.text??''),'ورود متن','InsertText',v.range):insertTextAtSelection(String(v??''),'ورود متن','InsertText');const active=document.activeElement?.closest?.('.farast-editor');const selectedBlock=state.selection?.start?.blockId;const activeBlocks=(active?.dataset.blockIds||'').split(',').filter(Boolean);if(inserted&&selectedBlock&&!activeBlocks.includes(selectedBlock))flushLayout(true);return inserted;});
bind('DeleteRange',v=>deleteSelection(v?.backward!==false));
bind('FormatText',v=>{const r=mutateSelectedRuns('قالب‌بندی',v?.patch||{},v?.range||null);flushLayout(true);return r;});
bind('NormalizeText',v=>{const sel=v?.range||selectionRange();if(!sel)return false;const text=v?.text??sel.text??'';return replaceSelectionText('نرمال‌سازی فارسی',normalizeFa(text),'NormalizeText',sel)});
bind('SetParagraphStyle',v=>blockStyle(v?.tag||'p'));
bind('SetDirection',v=>setBlockDirection(v?.direction==='ltr'?'ltr':'rtl'));
bind('SplitParagraph',splitParagraph);
bind('MergeParagraph',v=>mergeParagraph(v?.backward!==false));
bind('InsertPageBreak',()=>{const result=insertPageBreak();flushLayout(true);return result;});
bind('InsertTable',table);
bind('InsertImage',image);
bind('InsertLink',v=>wrapLink(v?.href||''));
bind('AddComment',openComment);
bind('RemoveComment',removeComment);
bind('AddBookmark',addBookmark);
bind('RemoveBookmark',removeBookmark);
bind('undo',undo);bind('redo',redo);bind('bold',()=>mutateSelectedRuns('پررنگ',{bold:true}));bind('italic',()=>mutateSelectedRuns('کج',{italic:true}));bind('underline',()=>mutateSelectedRuns('زیرخط',{underline:true}));bind('strike',()=>mutateSelectedRuns('خط‌خورده',{strike:true}));
bind('font',()=>setStyle('fontFamily',prompt('قلم','B Nazanin')||'B Nazanin'));bind('fontSize',()=>setStyle('fontSize',(prompt('اندازه بر حسب پوینت','16')||'16')+'pt'));bind('color',()=>setStyle('color',prompt('رنگ متن','#182433')||'#182433'));bind('highlight',()=>setStyle('backgroundColor',prompt('رنگ پس‌زمینه متن','#fff2a6')||'#fff2a6'));
bind('right',()=>align('right'));bind('center',()=>align('center'));bind('left',()=>align('left'));bind('justify',()=>align('justify'));bind('rtl',()=>setBlockDirection('rtl'));bind('ltr',()=>setBlockDirection('ltr'));bind('docRtl',()=>setDocumentDirection('rtl'));bind('docLtr',()=>setDocumentDirection('ltr'));
bind('normal',()=>blockStyle('p'));bind('h1',()=>blockStyle('h1'));bind('h2',()=>blockStyle('h2'));bind('h3',()=>blockStyle('h3'));bind('quote',()=>blockStyle('blockquote'));
bind('ul',()=>toggleList(false));bind('ol',()=>toggleList(true));bind('indent',v=>indentListItem(Number(v?.delta||1),v));bind('outdent',v=>indentListItem(-1,v));
bind('copy',async()=>{const s=selectionRange();if(s?.text)await navigator.clipboard?.writeText(s.text)});bind('cut',async()=>{const s=selectionRange();if(!s?.text)return false;await navigator.clipboard?.writeText(s.text);return deleteSelection(true)});bind('paste',async()=>{const t=await navigator.clipboard?.readText();if(t!=null)insertTextAtSelection(t,'چسباندن','Paste')});bind('selectAll',()=>selectAllSelection());

bind('pageBreak',()=>{const result=insertPageBreak();flushLayout(true);return result;});bind('table',table);bind('image',image);bind('link',()=>{const u=prompt('نشانی پیوند','https://');if(u)wrapLink(u)});bind('header',()=>setHeader(prompt('سربرگ','')??''));bind('footer',()=>setFooter(prompt('پابرگ','')??''));
bind('pageNumber',()=>transaction('شماره صفحه',model=>{model.fields=model.fields||[];if(!model.fields.some(x=>x.type==='pageNumber'))model.fields.push({id:uid(),type:'pageNumber',format:'arabic'})},{command:'InsertPageNumber'}));bind('paper',()=>setPaper(prompt('اندازه صفحه: A4 / A5 / Letter','A4')));bind('orientation',setOrientation);bind('margin',setMargin);bind('lineHeight',setLineHeight);bind('paragraphSpacing',setParagraphSpacing);bind('pageColor',setPageColor);bind('border',setBorder);
bind('toc',insertToc);bind('bookmark',addBookmark);bind('removeBookmark',removeBookmark);bind('find',openFind);bind('comment',openComment);bind('navigation',()=>togglePanel('navigationPane'));bind('ai',()=>togglePanel('aiSidebar'));bind('zoomOut',()=>setZoom(state.zoom-.1));bind('zoomIn',()=>setZoom(state.zoom+.1));bind('print',()=>window.print());bind('fullscreen',()=>document.documentElement.requestFullscreen?.());bind('aiPanel',()=>togglePanel('aiSidebar'));bind('aiProof',()=>runAI('selection.proofread'));bind('aiRewrite',()=>runAI('selection.rewrite'));bind('aiShorten',()=>runAI('selection.shorten'));bind('aiSummarize',()=>runAI('selection.summarize'));bind('aiTranslate',()=>runAI('selection.translate'));bind('ocr',()=>$('#source').click());bind('source',()=>$('#source').click());bind('versions',openVersions);bind('voice',()=>window.FarastVoiceRuntime?.open?.()||false);
bind('insertText',v=>command('InsertText',v));bind('deleteRange',v=>command('DeleteRange',v));bind('splitParagraph',v=>command('SplitParagraph',v));bind('mergeParagraph',v=>command('MergeParagraph',v));bind('insertLink',v=>command('InsertLink',v));bind('insertTable',v=>command('InsertTable',v));bind('insertImage',v=>command('InsertImage',v));bind('addTableRow',addTableRow);bind('removeTableRow',removeTableRow);bind('addTableColumn',addTableColumn);bind('removeTableColumn',removeTableColumn);bind('addComment',openComment);bind('removeComment',removeComment);bind('footnote',()=>toast('پاورقی ساختاری هنوز در مدل صفحه فعال نیست.','error'));bind('watermark',()=>toast('واترمارک هنوز در مدل سند فعال نیست.','error'));bind('blankPage',()=>insertPageBreak());bind('addBookmark',addBookmark);bind('removeBookmark',removeBookmark);bind('navigateBookmark',navigateBookmark);
};

const wrapLink=u=>mutateSelectedRuns('پیوند',{href:u});const setHeader=v=>{transaction('سربرگ',model=>{state.pageSettings.header=v;model.settings={...model.settings,header:v};model.sections[0].header={blocks:v?[{id:'header-1',type:'paragraph',runs:[{text:v}]}]:[]}})};
const setFooter=v=>{transaction('پابرگ',model=>{state.pageSettings.footer=v;model.settings={...model.settings,footer:v};model.sections[0].footer={blocks:v?[{id:'footer-1',type:'paragraph',runs:[{text:v}]}]:[]}})};
const setPaper=v=>{v=v.trim();if(!['A4','A5','Letter'].includes(v))return;transaction('اندازه صفحه',model=>{state.pageSettings.paper=v;model.settings={...model.settings,paper:v}})};
const setOrientation=()=>transaction('جهت صفحه',model=>{state.pageSettings.orientation=state.pageSettings.orientation==='portrait'?'landscape':'portrait';model.settings={...model.settings,orientation:state.pageSettings.orientation}});
const setMargin=()=>transaction('حاشیه',model=>{state.pageSettings.margin=({normal:'narrow',narrow:'wide',wide:'normal'})[state.pageSettings.margin];const m=state.pageSettings.margin==='narrow'?15:state.pageSettings.margin==='wide'?35:25;model.settings={...model.settings,margin_top:m,margin_right:m,margin_bottom:m,margin_left:m}});
const setLineHeight=()=>{const v=prompt('ضریب فاصله خطوط','1.8');if(!v)return;const sel=selectionRange();if(!sel)return;transaction('فاصله خطوط',model=>{const b=model.sections[0].blocks.find(x=>x.id===sel.start.blockId);if(b)b.lineHeight=v})};
const setParagraphSpacing=()=>{const v=prompt('فاصله بعد پاراگراف بر حسب px','10');if(!v)return;const sel=selectionRange();if(!sel)return;transaction('فاصله پاراگراف',model=>{const b=model.sections[0].blocks.find(x=>x.id===sel.start.blockId);if(b)b.paragraphSpacing=Number(v)})};
const setPageColor=()=>{const v=(prompt('رنگ صفحه','#ffffff')||'').trim();if(!v)return;transaction('رنگ صفحه',model=>{model.settings={...model.settings,pageColor:v};state.pageSettings.pageColor=v},{command:'SetPageColor',input:{value:v}})};
const setBorder=()=>{transaction('کادر صفحه',model=>{model.settings={...model.settings,border:!model.settings?.border}},{command:'SetPageBorder',input:{enabled:!state.model?.settings?.border}})};
const insertToc=()=>{const headings=(state.model?.sections?.[0]?.blocks||[]).filter(b=>b.type==='heading');if(!headings.length)return toast('ابتدا عنوان ایجاد کنید.','error');const list={id:uid(),type:'list',ordered:true,items:headings.map(h=>({id:uid(),level:0,runs:[{id:uid(),text:runsText(h.runs||[])||'عنوان'}]}))};transaction('فهرست مطالب',model=>{const blocks=model.sections[0].blocks||[],idx=blocks.length;blocks.splice(idx,0,{id:uid(),type:'heading',level:2,runs:[{id:uid(),text:'فهرست مطالب'}]},list)},{command:'InsertTableOfContents',input:{count:headings.length}})};
const insertBookmark=()=>{const n=prompt('نام نشانه','نشانک-'+Date.now());if(n)insertHtml('<span id="'+escapeHtml(n)+'"></span>')};
const toggleTrack=()=>{app.classList.toggle('track-changes');toast(app.classList.contains('track-changes')?'ردگیری تغییرات فعال شد':'ردگیری تغییرات غیرفعال شد')};
const acceptChange=()=>{const x=document.querySelector('.farast-suggestion');if(x){mutate('پذیرش تغییر',()=>x.replaceWith(document.createTextNode(x.textContent||'')))}};
const rejectChange=()=>{const x=document.querySelector('.farast-suggestion');if(x){mutate('رد تغییر',()=>x.remove())}};
const setZoom=z=>{state.zoom=Math.min(1.5,Math.max(.6,z));const label=$('#zoomValue'),viewport=$('#pagesViewport');if(label)label.textContent=Math.round(state.zoom*100)+'%';if(viewport)viewport.style.zoom=state.zoom;};
const togglePanel=id=>{const panel=$('#'+id);if(!panel)return;const opening=panel.classList.contains('hidden');panel.classList.toggle('hidden',!opening);panel.classList.toggle('open',opening);};
const openFind=()=>{$('#findDialog').hidden=false;$('#findInput').focus()};
const search=next=>{const q=normalizeFa($('#findInput').value);if(!q)return;const matches=[];for(const b of state.model?.sections?.[0]?.blocks||[]){if(b.type==='table')for(const row of b.rows||[])for(const cell of row.cells||[]){const i=runsText(cell.runs||[]).indexOf(q);if(i>=0)matches.push({blockId:b.id,cellId:cell.id,start:i,end:i+q.length,text:q})}else if(b.type==='list')for(const item of b.items||[]){const i=runsText(item.runs||[]).indexOf(q);if(i>=0)matches.push({blockId:b.id,itemId:item.id,start:i,end:i+q.length,text:q})}else{const i=runsText(b.runs||[]).indexOf(q);if(i>=0)matches.push({blockId:b.id,start:i,end:i+q.length,text:q})}}if(!matches.length)return toast('عبارت پیدا نشد');let idx=0;if(next&&state.selection){const p=matches.findIndex(m=>m.blockId===state.selection.start?.blockId&&m.start>=(state.selection.end?.offset||0));idx=p>=0?p:0}const m=matches[idx];state.selection={start:{blockId:m.blockId,offset:m.start,itemId:m.itemId,cellId:m.cellId},end:{blockId:m.blockId,offset:m.end,itemId:m.itemId,cellId:m.cellId},direction:'forward',affinity:'downstream',text:m.text};renderPages(state.model.sections[0].blocks,state.selection)};
const replaceAll=()=>{const q=normalizeFa($('#findInput').value),v=normalizeFa($('#replaceInput').value);if(!q)return;transaction('جایگزینی همه',m=>{for(const b of m.sections[0].blocks||[]){if(b.runs)b.runs=b.runs.map(r=>({...r,text:(r.text||'').split(q).join(v)}));for(const item of b.items||[])item.runs=(item.runs||[]).map(r=>({...r,text:(r.text||'').split(q).join(v)}));for(const row of b.rows||[])for(const cell of row.cells||[])cell.runs=(cell.runs||[]).map(r=>({...r,text:(r.text||'').split(q).join(v)}))}},{command:'ReplaceAll',input:{query:q,replacement:v}})};
const openComment=()=>{if(!getSelectionInfo()?.text)return toast('برای نظر، متن را انتخاب کنید.','error');$('#commentText').value='';$('#commentDialog').hidden=false;$('#commentText').focus()};
const saveComment=()=>{const i=getSelectionInfo(),text=$('#commentText').value.trim();if(!i||!text)return;transaction('ثبت نظر',model=>{model.comments=model.comments||[];model.comments.push({id:uid(),authorId:null,author:'کاربر',timestamp:new Date().toISOString(),text,anchor:{start:i.start,end:i.end,blockId:i.blockId},resolved:false});state.comments=model.comments});document.querySelector('[data-block-id="'+CSS.escape(i.blockId)+'"]')?.classList.add('farast-comment-mark');$('#commentDialog').hidden=true;toast('نظر ثبت شد','ok')};
const refreshNavigation=()=>{const box=$('#navigationItems');if(!box)return;const hs=[...document.querySelectorAll('.farast-editor h1,.farast-editor h2,.farast-editor h3')];box.innerHTML=hs.length?'':'<span class="muted">هنوز عنوانی وجود ندارد.</span>';hs.forEach((h,i)=>{const b=document.createElement('button');b.className='nav-item level-'+h.tagName.slice(1);b.textContent=h.textContent||'عنوان';b.onclick=()=>h.scrollIntoView({behavior:'smooth',block:'center'});box.appendChild(b)})};
const addBookmark=()=>{const s=selectionRange();if(!s)return;const name=(prompt('نام نشانک','نشانک-'+Date.now())||'').trim();if(!name)return;transaction('افزودن نشانک',m=>{m.bookmarks=m.bookmarks||[];m.bookmarks.push({id:uid(),name,blockId:s.start.blockId,offset:s.start.offset})},{command:'AddBookmark',input:{name,position:s.start}})};
const removeBookmark=()=>{const s=selectionRange();if(!s)return;transaction('حذف نشانک',m=>{m.bookmarks=(m.bookmarks||[]).filter(x=>!(x.blockId===s.start.blockId&&Number(x.offset)===Number(s.start.offset)))},{command:'RemoveBookmark',input:{position:s.start}})};
const removeComment=()=>{const s=selectionRange();if(!s)return;transaction('حذف نظر',m=>{m.comments=(m.comments||[]).filter(x=>!(x.anchor?.start?.blockId===s.start.blockId&&Number(x.anchor?.start?.offset)===Number(s.start.offset)))},{command:'RemoveComment',input:{position:s.start}})};
const navigateBookmark=()=>{const name=(prompt('نام نشانک برای رفتن')||'').trim();if(!name)return;const b=(state.model?.bookmarks||[]).find(x=>x.name===name);if(!b)return toast('نشانک پیدا نشد.','error');state.selection={start:{blockId:b.blockId,offset:Number(b.offset||0)},end:{blockId:b.blockId,offset:Number(b.offset||0)},direction:'forward',affinity:'downstream',text:''};renderPages(state.model.sections[0].blocks,state.selection)};
const updateStats=()=>{captureModel();const text=state.model?.plain_text||'';const words=text.trim()?text.trim().split(/\s+/u).length:0;$('#statusWords').textContent=nf(words);$('#totalPages').textContent=nf(getEditors().length);const first=state.selection?.start?.blockId?document.querySelector('[data-block-id="'+CSS.escape(state.selection.start.blockId)+'"]'):null;const p=first?.closest('.farast-page');$('#currentPage').textContent=nf(p?.dataset.page||1)};
const updateToolbarState=()=>{const i=getSelectionInfo();if(i?.start?.blockId)state.selection=i;document.querySelectorAll('.farast-ribbon button[data-command]').forEach(x=>{x.classList.remove('active','mixed');delete x.dataset.state});if(!i)return;const blocks=state.model?.sections?.[0]?.blocks||[],si=blocks.findIndex(b=>b.id===i.start.blockId),ei=blocks.findIndex(b=>b.id===i.end.blockId);if(si<0||ei<0)return;const values={bold:[],italic:[],underline:[],strike:[],font:[],fontSize:[],color:[],highlight:[]};const collect=runs=>{for(const run of runs||[])for(const key of Object.keys(values))values[key].push(key==='highlight'?run.highlight||'':key==='color'?run.color||'':run[key]??'')};if(i.cellId){const b=blocks[si],cell=b?.rows?.flatMap(r=>r.cells||[]).find(x=>x.id===i.cellId);if(cell)collect(cell.runs)}else if(i.itemId){const b=blocks[si],item=b?.items?.find(x=>x.id===i.itemId);if(item)collect(item.runs)}else for(let bi=Math.min(si,ei);bi<=Math.max(si,ei);bi++){const b=blocks[bi];if(!b?.runs)continue;const text=runsText(b.runs),start=bi===si?i.start.offset:0,end=bi===ei?i.end.offset:text.length;collect(sliceRuns(b.runs,start,end))}for(const [cmd,vals] of Object.entries(values)){const btn=document.querySelector('.farast-ribbon [data-command="'+cmd+'"]');if(!btn||!vals.length)continue;const normalized=vals.map(v=>String(v));const booleanCmd=['bold','italic','underline','strike'].includes(cmd);const all=booleanCmd?vals.every(Boolean):normalized.length>0&&normalized.every(v=>v===normalized[0]&&v!=='');const none=booleanCmd?vals.every(v=>!v):false;if(btn.tagName==='SELECT'&&new Set(normalized).size===1){const value=normalized[0].replace(/^["']|["']$/g,'');if([...btn.options].some(o=>o.value===value))btn.value=value}else if(btn.type==='color'&&new Set(normalized).size===1&&/^#[0-9a-f]{6}$/i.test(normalized[0]))btn.value=normalized[0];if(btn.tagName==='BUTTON'){if(all)btn.classList.add('active');else if(!none){btn.classList.add('mixed');btn.dataset.state='mixed'}}if(['font','fontSize','color','highlight'].includes(cmd)&&normalized.length&&new Set(normalized).size===1)btn.dataset.value=normalized[0]}const dirs=new Set(),aligns=new Set();for(let bi=Math.min(si,ei);bi<=Math.max(si,ei);bi++){if(blocks[bi]?.direction)dirs.add(blocks[bi].direction);if(blocks[bi]?.alignment)aligns.add(blocks[bi].alignment)}for(const d of dirs){const btn=document.querySelector('.farast-ribbon button[data-command="'+d+'"]');if(btn)btn.classList.add('active')}for(const a of aligns){const btn=document.querySelector('.farast-ribbon button[data-command="'+a+'"]');if(btn)btn.classList.add('active')}};
const renderRibbon=tab=>{const r=$('#ribbon');r.innerHTML='';const labels={copy:'کپی',cut:'برش',paste:'چسباندن',selectAll:'انتخاب همه',undo:'واگرد',redo:'انجام دوباره',font:'قلم',fontSize:'اندازه',bold:'پررنگ',italic:'کج',underline:'زیرخط',strike:'خط‌خورده',color:'رنگ',highlight:'هایلایت',rtl:'راست‌به‌چپ',ltr:'چپ‌به‌راست',docRtl:'جهت سند: راست‌به‌چپ',docLtr:'جهت سند: چپ‌به‌راست',right:'راست‌چین',center:'وسط‌چین',left:'چپ‌چین',justify:'دوطرفه',ul:'فهرست گلوله‌ای',ol:'فهرست شماره‌دار',indent:'افزایش تورفتگی',outdent:'کاهش تورفتگی',normal:'عادی',h1:'عنوان ۱',h2:'عنوان ۲',h3:'عنوان ۳',quote:'نقل‌قول',find:'یافتن',comment:'نظر',pageBreak:'شکست صفحه',blankPage:'صفحه خالی',table:'جدول',image:'تصویر',link:'پیوند',header:'سربرگ',footer:'پابرگ',pageNumber:'شماره صفحه',paper:'اندازه صفحه',orientation:'جهت صفحه',margin:'حاشیه',lineHeight:'فاصله خطوط',paragraphSpacing:'فاصله پاراگراف',pageColor:'رنگ صفحه',border:'کادر',watermark:'واترمارک',toc:'فهرست مطالب',footnote:'پاورقی',bookmark:'نشانه',versions:'تاریخچه',track:'ردگیری تغییرات',accept:'پذیرش',reject:'رد',navigation:'پیمایش',ai:'دستیار AI',zoomOut:'کاهش بزرگ‌نمایی',zoomIn:'افزایش بزرگ‌نمایی',print:'چاپ',fullscreen:'تمام‌صفحه',voice:'تایپ صوتی',aiPanel:'پنل AI',aiProof:'اصلاح AI',aiRewrite:'بازنویسی AI',aiShorten:'کوتاه‌سازی AI',aiSummarize:'خلاصه AI',aiTranslate:'ترجمه AI',source:'فایل',ocr:'OCR'};const icons={copy:'fa-copy',cut:'fa-scissors',paste:'fa-paste',selectAll:'fa-object-group',undo:'fa-rotate-left',redo:'fa-rotate-right',font:'fa-font',fontSize:'fa-text-height',bold:'fa-bold',italic:'fa-italic',underline:'fa-underline',strike:'fa-strikethrough',color:'fa-palette',highlight:'fa-highlighter',rtl:'fa-arrow-right-long',ltr:'fa-arrow-left-long',docRtl:'fa-file-lines',docLtr:'fa-file-lines',right:'fa-align-right',center:'fa-align-center',left:'fa-align-left',justify:'fa-align-justify',ul:'fa-list-ul',ol:'fa-list-ol',indent:'fa-indent',outdent:'fa-outdent',normal:'fa-paragraph',h1:'fa-heading',h2:'fa-heading',h3:'fa-heading',quote:'fa-quote-right',find:'fa-magnifying-glass',comment:'fa-comment',pageBreak:'fa-scissors',blankPage:'fa-file-circle-plus',table:'fa-table',image:'fa-image',link:'fa-link',header:'fa-heading',footer:'fa-align-center',pageNumber:'fa-list-ol',paper:'fa-file-lines',orientation:'fa-arrows-left-right',margin:'fa-border-all',lineHeight:'fa-arrows-up-down',paragraphSpacing:'fa-arrows-up-down',pageColor:'fa-fill-drip',border:'fa-border-all',watermark:'fa-stamp',toc:'fa-list',footnote:'fa-note-sticky',bookmark:'fa-bookmark',versions:'fa-clock-rotate-left',track:'fa-code-compare',accept:'fa-check',reject:'fa-xmark',navigation:'fa-list',ai:'fa-wand-magic-sparkles',zoomOut:'fa-magnifying-glass-minus',zoomIn:'fa-magnifying-glass-plus',print:'fa-print',fullscreen:'fa-expand',voice:'fa-microphone-lines',aiPanel:'fa-wand-magic-sparkles',aiProof:'fa-spell-check',aiRewrite:'fa-pen-to-square',aiShorten:'fa-compress',aiSummarize:'fa-align-left',aiTranslate:'fa-language',source:'fa-file-arrow-up',ocr:'fa-file-waveform'};(toolbar[tab]||toolbar.home).forEach(group=>{const g=document.createElement('div');g.className='farast-ribbon-group';g.dataset.group=group[1];group.slice(2).forEach(a=>{let b;if(a==='font'||a==='fontSize'){b=document.createElement('select');b.dataset.command=a;b.className='farast-tool-select';b.title=a==='font'?'خانواده قلم':'اندازه بر حسب پوینت';b.setAttribute('aria-label',a==='font'?'خانواده قلم':'اندازه قلم بر حسب پوینت');const options=a==='font'?[['B Nazanin','B Nazanin'],['B Mitra','B Mitra'],['B Titr','B Titr'],['Vazirmatn','Vazirmatn'],['IRANSansX','IRANSansX'],['Tahoma','Tahoma'],['Arial','Arial']]:[['8pt','۸'],['9pt','۹'],['10pt','۱۰'],['11pt','۱۱'],['12pt','۱۲'],['14pt','۱۴'],['16pt','۱۶'],['18pt','۱۸'],['20pt','۲۰'],['24pt','۲۴'],['28pt','۲۸'],['32pt','۳۲'],['36pt','۳۶'],['48pt','۴۸'],['72pt','۷۲']];options.forEach(([value,label])=>{const option=document.createElement('option');option.value=value;option.textContent=label;b.appendChild(option)});b.value=a==='font'?'B Nazanin':'16pt';b.addEventListener('mousedown',()=>{const selection=getSelectionInfo();if(selection?.start?.blockId)state.selection=selection});b.addEventListener('change',()=>setStyle(a==='font'?'fontFamily':'fontSize',b.value))}else if(a==='color'||a==='highlight'){b=document.createElement('input');b.type='color';b.dataset.command=a;b.className='farast-tool-color';b.title=a==='color'?'رنگ متن':'رنگ پس‌زمینه متن';b.setAttribute('aria-label',b.title);b.value=a==='color'?'#182433':'#fff2a6';b.addEventListener('mousedown',()=>{const selection=getSelectionInfo();if(selection?.start?.blockId)state.selection=selection});b.addEventListener('change',()=>setStyle(a==='color'?'color':'backgroundColor',b.value))}else{b=document.createElement('button');b.type='button';b.dataset.command=a;b.className='farast-tool-button';b.title=labels[a]||a;b.setAttribute('aria-label',labels[a]||a);const icon=icons[a]||'fa-circle';b.innerHTML='<i class="fa-solid '+icon+'" aria-hidden="true"></i>';if(['paper','margin','lineHeight','paragraphSpacing'].includes(a))b.classList.add('has-menu');b.addEventListener('mousedown',e=>{const selection=getSelectionInfo();if(selection?.start?.blockId)state.selection=selection;e.preventDefault()});b.addEventListener('click',()=>command(a))}g.appendChild(b)});r.appendChild(g)})};const openVersions=async()=>{if(!state.documentId)return;const d=$('#versionDialog'),l=$('#versionList');d.hidden=false;l.textContent='در حال دریافت…';try{const j=await api('/editor/documents/'+state.documentId+'/versions');l.innerHTML='';(j.versions||[]).forEach(v=>{const row=document.createElement('div');row.className='farast-version-item';row.innerHTML='<span>'+escapeHtml(v.label||'نسخه')+' — '+new Date(v.created_at).toLocaleString('fa-IR')+'</span><button type="button">بازیابی</button>';row.querySelector('button').onclick=async()=>{if(!confirm('نسخه انتخاب‌شده بازیابی شود؟'))return;await api('/editor/documents/'+state.documentId+'/versions/'+v.id+'/restore',{method:'POST'});await loadState();d.hidden=true};l.appendChild(row)})}catch(e){l.textContent=e.message}};
const loadState=async()=>{if(!state.documentId)return;const j=await api('/editor/documents/'+state.documentId+'/state');$('#docTitle').value=j.title||'سند جدید';state.revision=Number(j.revision||0);const serverSettings=j.page_settings||{};state.pageSettings={...state.pageSettings,...serverSettings,fontFamily:serverSettings.font_family||state.pageSettings.fontFamily,fontSize:Number(serverSettings.font_size||state.pageSettings.fontSize)};if(j.document_model){state.model=j.document_model}else{const box=document.createElement('div');box.innerHTML=ensureIds(j.content);state.model={schema:3,type:'document',id:uid(),title:j.title||'سند جدید',language:'fa',direction:state.pageSettings.direction,settings:{...state.pageSettings},sections:[{id:'section-1',settings:{},header:{blocks:[]},footer:{blocks:[]},blocks:[...box.children].map(makeBlock),footnotes:[]}],comments:[],reviewChanges:[],review:[],bookmarks:[],resources:[],fields:[]}}normalizeModel();const ms=state.model.settings||{};state.pageSettings={...state.pageSettings,...ms,pageColor:ms.pageColor||state.pageSettings.pageColor,fontFamily:ms.font_family||ms.fontFamily||state.pageSettings.fontFamily,fontSize:Number(ms.font_size||ms.fontSize||state.pageSettings.fontSize)};renderPages(state.model.sections[0].blocks);state.lastCommittedModel=cloneModel(state.model);state.dirty=false;setStatus('ذخیره شد','ok')};
const createDocument=async()=>{const projectId=app.dataset.projectId?Number(app.dataset.projectId):null;const j=await api('/editor/documents',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({title:$('#docTitle').value||'سند جدید',project_id:projectId||undefined})});state.documentId=Number(j.document_id);window.__farastDocId=state.documentId;state.revision=Number(j.revision||1);if(j.page_settings){state.pageSettings={...state.pageSettings,...j.page_settings,fontFamily:j.page_settings.font_family||state.pageSettings.fontFamily,fontSize:Number(j.page_settings.font_size||state.pageSettings.fontSize)}}try{const url=new URL(window.location.href);url.searchParams.delete('project');url.searchParams.set('document',String(state.documentId));window.history.replaceState({},'',url.toString())}catch{}return j};
const saveNow=async(source='manual')=>{clearTimeout(state.saveTimer);if(state.saving){state.saveQueued=true;return state.saveCompletion||Promise.resolve()}captureModel();state.saving=true;setStatus('در حال ذخیره…');const run=async()=>{try{if(!state.documentId)await createDocument();const j=await api('/editor/save',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({document_id:state.documentId,title:$('#docTitle').value||'سند جدید',content:htmlSnapshot(),document_model:state.model,revision:state.revision,source,page_settings:{paper:state.pageSettings.paper,orientation:state.pageSettings.orientation,margin_top:Number(state.model?.settings?.margin_top??25),margin_right:Number(state.model?.settings?.margin_right??25),margin_bottom:Number(state.model?.settings?.margin_bottom??25),margin_left:Number(state.model?.settings?.margin_left??25),header_distance:Number(state.model?.settings?.header_distance??12),footer_distance:Number(state.model?.settings?.footer_distance??12),direction:state.pageSettings.direction,font_family:state.pageSettings.fontFamily,font_size:state.pageSettings.fontSize,header:state.pageSettings.header,footer:state.pageSettings.footer,pageColor:state.model?.settings?.pageColor||'',border:state.model?.settings?.border!==false}})});if(j.conflict){setStatus('تعارض نسخه','error');localStorage.setItem('farast.editor.recovery',JSON.stringify({documentId:state.documentId,title:$('#docTitle').value,revision:state.revision,model:state.model,savedAt:new Date().toISOString(),reason:'server-conflict'}));toast('سند در دستگاه دیگری تغییر کرده است؛ نسخه محلی برای بازیابی نگه‌داری شد.','error');return j}state.revision=Number(j.revision||state.revision);state.dirty=false;localStorage.removeItem('farast.editor.recovery');setStatus('ذخیره شد','ok');return j}catch(e){setStatus(navigator.onLine?'ذخیره ناموفق':'آفلاین · در انتظار اتصال','error');localStorage.setItem('farast.editor.recovery',JSON.stringify({documentId:state.documentId,title:$('#docTitle').value,revision:state.revision,model:state.model,savedAt:new Date().toISOString()}));throw e}};const completion=(async()=>{try{return await run()}finally{state.saving=false;if(state.saveQueued){state.saveQueued=false;try{return await saveNow('autosave')}catch(error){throw error}}}})();state.saveCompletion=completion;try{return await completion}finally{if(state.saveCompletion===completion)state.saveCompletion=null}};
const scheduleSave=()=>{clearTimeout(state.saveTimer);setStatus(navigator.onLine?'در حال تغییر…':'آفلاین · تغییرات روی دستگاه نگه‌داری می‌شود');state.saveTimer=setTimeout(()=>saveNow('autosave').catch(()=>{}),1000)};
const runAI=async operation=>{const i=getSelectionInfo();let text=i?.text||'';const scope=$('#aiScope').value;const selectionSnapshot=i?{...i}:null;if(scope==='document')text=state.model.sections[0].blocks.map(b=>b.type==='table'?(b.rows||[]).flatMap(r=>r.cells||[]).map(x=>runsText(x.runs)).join(' '):b.type==='list'?(b.items||[]).map(x=>runsText(x.runs)).join(' '):runsText(b.runs)).join('\n');else if(!text)return toast('ابتدا متن را انتخاب کنید.','error');const preview=$('#aiPreview');$('#aiStatus').textContent='در حال پردازش…';try{const j=await api('/editor/ai/assist',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({operation,text,processing_mode:'automatic',document_id:state.documentId,before_cursor:'',after_cursor:'',tone:operation==='selection.tone'?'formal':undefined})});const result=j.text||j.result?.text||j.suggestions?.[0]?.text;if(!result)throw new Error('پاسخ AI بدون نتیجه قابل ویرایش بود.');preview.hidden=false;preview.innerHTML='<div>'+escapeHtml(result)+'</div><div class="preview-actions"><button class="accept" type="button" id="aiAccept">پذیرش</button><button type="button" id="aiReject">رد</button></div>';$('#aiStatus').textContent='پیشنهاد آماده است.';$('#aiAccept').onclick=()=>{if(!selectionSnapshot){$('#aiStatus').textContent='برای پذیرش این پیشنهاد، ابتدا یک محدوده متن انتخاب کنید.';return}state.selection=selectionSnapshot;if(replaceSelectionText('تغییر AI',result)){preview.hidden=true;$('#aiStatus').textContent='تغییر AI پذیرفته شد.'}};$('#aiReject').onclick=()=>{preview.hidden=true;$('#aiStatus').textContent='پیشنهاد رد شد.'}}catch(e){$('#aiStatus').textContent=e.message||'پردازش AI ناموفق بود.'}};
const uploadFile=async file=>{if(file.type.startsWith('image/'))return insertImageFile(file);setStatus('در حال بارگذاری فایل…');const fd=new FormData();fd.append('source',file);try{const j=await api('/editor/upload',{method:'POST',body:fd});if(!app.dataset.authenticated||app.dataset.authenticated!=='1'){location.href='/login?continue='+encodeURIComponent('/editor');return}const q=await api('/editor/preflight/estimate');if(q.mode==='deposit'&&q.deposit_rials>0){const a=await api('/editor/preflight/accept',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({accept:true})});if(a.checkout_url)return location.href=a.checkout_url}else if(q.mode==='confirm'){if(!confirm('برآورد اولیه '+nf(q.pages)+' صفحه و مبلغ '+nf(q.payable_estimate_rials)+' ریال است. ادامه می‌دهید؟')){await api('/editor/preflight/decline',{method:'POST'});return}await api('/editor/preflight/accept',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({accept:true})})}const a=await api('/editor/analyze',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({path:j.path,mime:j.mime,source_name:j.name,project_id:app.dataset.projectId?Number(app.dataset.projectId):undefined})});state.documentId=Number(a.document_id);window.__farastDocId=state.documentId;state.revision=0;const box=document.createElement('div');box.innerHTML=a.html||'<p><br></p>';const blocks=[...box.children].map(makeBlock);state.model={schema:3,type:'document',direction:'rtl',settings:{...state.pageSettings},sections:[{id:'section-1',blocks}],comments:[],review:[]};renderPages(blocks);$('#docTitle').value=j.name?.replace(/\.[^.]+$/,'')||'سند جدید';await saveNow('editor');setStatus('OCR تکمیل شد','ok')}catch(e){setStatus(e.message,'error');toast(e.message,'error')}};
registerCommands();
const init=async()=>{app.dataset.editorReady='0';normalizeModel();renderRibbon('home');$$('.farast-menu>button').forEach(btn=>btn.addEventListener('click',e=>{e.stopPropagation();const menu=btn.parentElement;$$('.farast-menu').forEach(m=>{if(m!==menu)m.classList.remove('is-open')});const open=menu.classList.toggle('is-open');btn.setAttribute('aria-expanded',open?'true':'false')}));$$('.farast-menu-panel [data-menu-command]').forEach(btn=>{btn.addEventListener('mousedown',e=>e.preventDefault());btn.addEventListener('click',()=>{const action=btn.dataset.menuCommand;$$('.farast-menu').forEach(m=>m.classList.remove('is-open'));if(action==='saveNow')return saveNow('manual');if(action==='exportDocx')return exportDoc('docx');if(action==='exportPdf')return exportDoc('pdf');if(action==='navigation')return togglePanel('navigationPane');if(action==='aiPanel')return togglePanel('aiSidebar');if(action==='zoomIn')return setZoom(state.zoom+.1);if(action==='zoomOut')return setZoom(state.zoom-.1);if(action==='fullscreen')return document.documentElement.requestFullscreen?.();if(action==='versions')return openVersions();return command(action)});});document.addEventListener('click',()=>$$('.farast-menu').forEach(m=>m.classList.remove('is-open')));renderRibbon('home');$$('.farast-tab').forEach(b=>b.onclick=()=>{$$('.farast-tab').forEach(x=>{x.classList.remove('active');x.setAttribute('aria-selected','false');x.setAttribute('tabindex','-1')});b.classList.add('active');b.setAttribute('aria-selected','true');b.setAttribute('tabindex','0');renderRibbon(b.dataset.tab)});$$('[data-close-panel]').forEach(b=>b.onclick=()=>{const panel=b.parentElement.parentElement;panel.classList.remove('open');panel.classList.add('hidden')});$('#mobileNav').onclick=()=>togglePanel('navigationPane');$('#saveNow').onclick=()=>saveNow('manual');$('#source').onchange=()=>$('#source').files[0]&&uploadFile($('#source').files[0]);$('#findNext').onclick=()=>search(true);$('#replaceAll').onclick=replaceAll;$('#replaceOne').onclick=()=>{const q=$('#findInput').value;if(getSelectionInfo()?.text===q)replaceSelectionText('جایگزینی',$('#replaceInput').value);else search(true)};$('#commentSave').onclick=saveComment;$$('[data-dialog-close]').forEach(b=>b.onclick=()=>b.closest('.farast-dialog').hidden=true);$('#exportDocx').onclick=()=>exportDoc('docx');$('#exportPdf').onclick=()=>exportDoc('pdf');$('#docTitle').oninput=scheduleSave;window.addEventListener('online',()=>{state.online=true;toast('اتصال برقرار شد');if(state.dirty)saveNow('recovery').catch(()=>{})});window.addEventListener('offline',()=>{state.online=false;setStatus('آفلاین · تغییرات محلی','error')});
 document.addEventListener('selectionchange',()=>{const i=getSelectionInfo(),active=document.activeElement,editorFocused=active?.closest?.('.farast-editor');if(i?.start?.blockId){state.selection={...i};if(editorFocused&&i.text)state.lastSelection={...i};else if(editorFocused&&!i.text)state.lastSelection=null}updateToolbarState()});
document.addEventListener('keydown',e=>{const inEditor=e.target.closest?.('.farast-editor'),inRibbon=e.target.closest?.('.farast-ribbon');if(!inEditor&&!inRibbon)return;if(e.key==='Tab'&&window.FarastEditor?.state?.selection?.start?.cellId){e.preventDefault();moveTableCell(e.shiftKey?'prev':'next');return;}const mod=e.ctrlKey||e.metaKey,k=e.key.toLowerCase();if(mod&&k==='z'){e.preventDefault();e.shiftKey?command('redo'):command('undo')}else if(mod&&k==='y'){e.preventDefault();command('redo')}else if(mod&&e.shiftKey&&k==='z'){e.preventDefault();command('redo')}else if(mod&&k==='s'){e.preventDefault();saveNow('manual')}else if(mod&&k==='f'){e.preventDefault();command('find')}else if(mod&&k==='h'){e.preventDefault();command('find')}else if(mod&&k==='b'){e.preventDefault();command('bold')}else if(mod&&k==='i'){e.preventDefault();command('italic')}else if(mod&&k==='u'){e.preventDefault();command('underline')}else if(mod&&k==='k'){e.preventDefault();command('link')}else if(mod&&k==='a'){e.preventDefault();command('selectAll')}else if(mod&&k==='c'){e.preventDefault();command('copy')}else if(mod&&k==='x'){e.preventDefault();const s=selectionRange();if(s?.text)navigator.clipboard?.writeText(s.text).then(()=>command('deleteRange',{backward:true}))}else if(mod&&k==='v'){e.preventDefault();navigator.clipboard?.readText().then(t=>command('insertText',t||''))}});
const handleBeforeInput=e=>{if(state.rendering||state.composing)return;const editor=e.target.closest?.('.farast-editor');if(!editor)return;const type=e.inputType||'';if(type==='insertCompositionText'||type==='insertFromComposition')return;if(type==='insertText'||type==='insertReplacementText'){const before=cloneModel(state.model);command('InsertText',e.data||'');if(!sameModel(before,state.model))e.preventDefault()}else if(type==='insertParagraph'){e.preventDefault();command('SplitParagraph')}else if(type==='insertLineBreak'){e.preventDefault();command('InsertText','\n')}else if(type==='deleteContentBackward'){e.preventDefault();command('DeleteRange',{backward:true})}else if(type==='deleteContentForward'){e.preventDefault();command('DeleteRange',{backward:false})}else if(type==='historyUndo'){e.preventDefault();command('undo')}else if(type==='historyRedo'){e.preventDefault();command('redo')}};
$('#pagesViewport').addEventListener('beforeinput',handleBeforeInput);
$('#pagesViewport').addEventListener('input',e=>{const editor=e.target.closest?.('.farast-editor');if(!editor||state.composing||e.isComposing)return;try{transaction('ورودی بومی',()=>syncActiveEditorModel(),{command:'InsertText',input:{native:true}})}catch(error){toast(error?.message||'ورود متن ناموفق بود.','error')}});
$('#pagesViewport').addEventListener('compositionstart',e=>{if(e.target.closest?.('.farast-editor')){state.composing=true;state.compositionBefore=cloneModel(state.model)}});
$('#pagesViewport').addEventListener('compositionend',e=>{const editor=e.target.closest?.('.farast-editor');if(!editor)return;state.composing=false;const ids=(editor.dataset.blockIds||'').split(',').filter(Boolean),parsed=[...(editor.children||[])].filter(n=>n.nodeType===1).map(n=>makeBlock(n));if(!parsed.length)return;transaction('ورودی ترکیبی',m=>{const blocks=m.sections[0].blocks||[],indexes=ids.map(id=>blocks.findIndex(b=>b.id===id)).filter(i=>i>=0);if(indexes.length){const start=Math.min(...indexes),end=Math.max(...indexes);blocks.splice(start,end-start+1,...parsed)}else if(blocks.length===1)m.sections[0].blocks=parsed;state.selection=getSelectionInfo()},{command:'InsertText',input:{composition:true}});state.compositionBefore=null});
 $('#pagesViewport').addEventListener('paste',e=>{
  if(!e.clipboardData)return;
  e.preventDefault();
  const html=e.clipboardData.getData('text/html'),text=e.clipboardData.getData('text/plain');
  if(html){
    const safe=document.createElement('div');safe.innerHTML=html;
    safe.querySelectorAll('script,style,iframe,object,embed,meta,link,form,input,button').forEach(n=>n.remove());
    const parsed=[...safe.querySelectorAll(':scope > p,:scope > div,:scope > h1,:scope > h2,:scope > h3,:scope > h4,:scope > h5,:scope > h6,:scope > ul,:scope > ol,:scope > table,:scope > blockquote')].map(n=>makeBlock(n)).filter(Boolean);
    if(parsed.length){
      const sel=selectionRange();
      transaction('چسباندن غنی',model=>{
        const blocks=model.sections[0].blocks||[];
        let idx=sel?.start?.blockId?blocks.findIndex(b=>b.id===sel.start.blockId):-1;
        if(idx<0)idx=blocks.length-1;
        if(sel?.text) {
          const s=blocks.findIndex(b=>b.id===sel.start.blockId),e=blocks.findIndex(b=>b.id===sel.end.blockId);
          if(s>=0&&e>=s){blocks.splice(s,Math.max(1,e-s+1),...parsed);idx=s}
          else blocks.splice(idx+1,0,...parsed);
        } else blocks.splice(idx+1,0,...parsed);
        const first=parsed[0];
        state.selection={start:{blockId:first.id,offset:0},end:{blockId:first.id,offset:0},direction:'forward',affinity:'downstream',text:''};
      },{command:'Paste',input:{format:'html'}});
      return;
    }
  }
  if(text)command('insertText',normalizeFa(text));
 });
 $('#aiActions').addEventListener('click',e=>{const b=e.target.closest('[data-ai-operation]');if(b)runAI(b.dataset.aiOperation)});
 try{const recovery=JSON.parse(localStorage.getItem('farast.editor.recovery')||'null');if(recovery?.model&&confirm('یک نسخه بازیابی‌نشده روی این دستگاه پیدا شد. بازیابی شود؟')){state.documentId=recovery.documentId;state.revision=recovery.revision||0;state.model=recovery.model;state.pageSettings={...state.pageSettings,...(recovery.model.settings||{})};renderPages(state.model.sections[0].blocks);setStatus('بازیابی‌شده','ok')}}catch{}
 normalizeModel();renderPages(state.model.sections[0].blocks);setStatus('آماده نوشتن','ok');
 if(!state.documentId){await createDocument();const hasLocalText=state.model?.sections?.some(s=>(s.blocks||[]).some(b=>runsText(b.runs||[]).trim().length>0));if(hasLocalText){captureModel();state.dirty=false;await saveNow('initial-local-edit')}else{await loadState()}}else if(!state.lastCommittedModel){await loadState()}state.lastCommittedModel=cloneModel(state.model);updateStats();try{if(state.documentId){const url=new URL(window.location.href);url.searchParams.delete('project');url.searchParams.set('document',String(state.documentId));window.history.replaceState({},'',url.toString())}}catch{}app.dataset.editorReady='1';
};
const exportDoc=async format=>{try{await saveNow('manual');const form=document.createElement('form');form.method='POST';form.action='/editor/export/'+format;form.innerHTML='<input type="hidden" name="_token" value="'+escapeHtml(csrf)+'"><input type="hidden" name="document_id" value="'+state.documentId+'">';document.body.appendChild(form);form.submit()}catch(e){toast(e.message,'error')}};
const selectAllSelection=()=>{
  const sections=state.model?.sections||[];
  const blocks=sections.flatMap(section=>(section.blocks||[]).map(block=>({section,block})));
  const textBlocks=blocks.filter(entry=>runsText(entry.block.runs||[]).length>0);
  if(!textBlocks.length)return null;
  const first=textBlocks[0],last=textBlocks[textBlocks.length-1];
  const anchor={sectionId:first.section.id,blockId:first.block.id,offset:0,offsetUnit:editorOffsetUnit};
  const focus={sectionId:last.section.id,blockId:last.block.id,offset:runsText(last.block.runs||[]).length,offsetUnit:editorOffsetUnit};
  const normalized=normalizeDocumentRange({anchor,focus});
  if(!normalized)return null;
  const selection={
    ...normalized,
    blockId:normalized.start.blockId,
    startOffset:normalized.start.offset,
    endOffset:normalized.end.offset,
    text:textBlocks.map(entry=>runsText(entry.block.runs||[])).join('\n')
  };
  state.selection=selection;
  state.lastSelection={...selection};
  restoreSelection(selection);
  return selection;
};
window.FarastEditor={state,execute:command,commands:commandRegistry,undo,redo,transaction,getSelection:getSelectionInfo,selectAll:selectAllSelection,restoreSelection,normalizePosition:normalizeDocumentPosition,normalizeRange:normalizeDocumentRange,comparePositions:compareDocumentPositions,offsetUnit:editorOffsetUnit,saveNow,reload:loadState,applyRemoteModel,recordRemoteTransaction,markSaved:r=>{state.revision=r;state.dirty=false},getPageSettings:()=>({...state.pageSettings}),getTransactions:()=>state.transactions.slice(),flushLayout};
init().catch(e=>{setStatus(e.message||'راه‌اندازی ویرایشگر ناموفق بود','error');toast(e.message||'راه‌اندازی ناموفق بود','error')});
});
})();