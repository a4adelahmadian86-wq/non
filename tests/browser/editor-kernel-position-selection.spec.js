const { test, expect } = require('@playwright/test');

test.afterEach(async ({ page }) => {
  try {
    const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content');
    if (csrf) {
      await page.evaluate(async token => {
        await fetch('/logout', {
          method: 'POST',
          headers: { 'X-CSRF-TOKEN': token, Accept: 'application/json' },
          credentials: 'same-origin',
        });
      }, csrf);
    }
  } catch (_) {}
});

test('Editor keeps canonical model positions, UTF-16 offsets and backward selection direction', async ({ page }) => {
  test.setTimeout(120_000);
  const password = `${process.env.GITHUB_RUN_ID || 'local'}-farast-e2e`;

  await page.goto('/login?continue=/projects/new');
  await page.locator('input[name="mobile"]').fill('09151234567');
  const phoneResponsePromise = page.waitForResponse(response => response.url().endsWith('/login/phone'));
  await page.getByRole('button', { name: /ادامه با شماره موبایل/ }).click();
  const phoneResponse = await phoneResponsePromise;
  if (!phoneResponse.ok()) {
    throw new Error(`/login/phone failed: ${phoneResponse.status()} ${await phoneResponse.text()}`);
  }

  await expect(page).toHaveURL(/\/login\/password/);
  await page.locator('input[name="password"]').fill(password);
  await page.getByRole('button', { name: 'ورود به حساب' }).click();
  await expect(page).toHaveURL(/\/projects\/new/);

  await page.locator('#choices .project-card').filter({ hasText: 'تایپ' }).first().click();
  await page.getByRole('button', { name: 'خودم تایپ می‌کنم' }).click();
  await page.locator('#choices .project-card').first().click();
  await page.getByRole('button', { name: 'ایجاد پروژه' }).click();
  await expect(page).toHaveURL(/\/editor(?:\?.*)?$/);
  await expect(page.locator('#farastWord')).toHaveAttribute('data-editor-ready', '1', { timeout: 10_000 });

  const editor = page.locator('#pagesViewport .farast-editor').first();
  await editor.click();
  const sample = 'می\u200cروم e\u0301 😀';
  await page.keyboard.insertText(sample);
  await expect(editor).toContainText(sample);

  const selectionProbe = await page.evaluate(sample => {
    const editorElement = document.querySelector('#pagesViewport .farast-editor');
    const walker = document.createTreeWalker(editorElement, NodeFilter.SHOW_TEXT);
    const nodes = [];
    let node;
    while ((node = walker.nextNode())) {
      if (node.nodeValue?.length) nodes.push(node);
    }
    if (!nodes.length) throw new Error('No text node was created by Editor input.');

    const nativeSelection = getSelection();
    const groups = new Map();
    for (const textNode of nodes) {
      nativeSelection.collapse(textNode, 0);
      const current = window.FarastEditor.getSelection();
      const position = current?.anchor;
      if (!position?.blockId) continue;
      const key = JSON.stringify([position.blockId, position.itemId || '', position.cellId || '']);
      const group = groups.get(key) || {
        blockId: position.blockId,
        itemId: position.itemId,
        cellId: position.cellId,
        nodes: [],
      };
      group.nodes.push(textNode);
      groups.set(key, group);
    }
    const group = [...groups.values()].find(entry => entry.nodes.map(entry => entry.nodeValue || '').join('').includes(sample));
    if (!group) {
      throw new Error('Sample text is not contained in one canonical model location: ' + JSON.stringify(
        [...groups.values()].map(entry => ({
          blockId: entry.blockId,
          itemId: entry.itemId,
          cellId: entry.cellId,
          text: entry.nodes.map(textNode => textNode.nodeValue || '').join(''),
        }))
      ));
    }
    const groupText = group.nodes.map(entry => entry.nodeValue || '').join('');
    const sampleStart = groupText.indexOf(sample);
    const locate = offset => {
      let remaining = offset;
      for (const textNode of group.nodes) {
        const length = textNode.nodeValue?.length || 0;
        if (remaining <= length) return { node: textNode, offset: remaining };
        remaining -= length;
      }
      const last = group.nodes[group.nodes.length - 1];
      return { node: last, offset: last.nodeValue?.length || 0 };
    };
    const start = locate(sampleStart);
    const end = locate(sampleStart + sample.length);
    nativeSelection.setBaseAndExtent(end.node, end.offset, start.node, start.offset);
    const canonical = window.FarastEditor.getSelection();
    const describeNode = value => {
      const element = value?.nodeType === 1 ? value : value?.parentElement;
      const chain = [];
      for (let current = element; current && chain.length < 6; current = current.parentElement) {
        chain.push({
          tag: current.tagName,
          blockId: current.dataset?.blockId,
          layoutSourceId: current.dataset?.layoutSourceId,
          itemId: current.dataset?.itemId,
          cellId: current.dataset?.cellId,
          className: typeof current.className === 'string' ? current.className : '',
        });
      }
      return { nodeType: value?.nodeType, nodeValue: value?.nodeValue, chain };
    };
    return {
      canonical,
      blockId: group.blockId,
      itemId: group.itemId,
      cellId: group.cellId,
      startOffset: sampleStart,
      endOffset: sampleStart + sample.length,
      debug: {
        nativeText: nativeSelection.toString(),
        nativeAnchorOffset: nativeSelection.anchorOffset,
        nativeFocusOffset: nativeSelection.focusOffset,
        canonicalDirection: canonical?.direction,
        canonicalAnchor: canonical?.anchor,
        canonicalFocus: canonical?.focus,
        groupText,
        groupBlockId: group.blockId,
        groupItemId: group.itemId,
        groupCellId: group.cellId,
        startOffset: sampleStart,
        endOffset: sampleStart + sample.length,
        anchor: describeNode(nativeSelection.anchorNode),
        focus: describeNode(nativeSelection.focusNode),
        editorBlockIds: editorElement.dataset.blockIds,
        editorChildren: [...editorElement.children].slice(0, 8).map(child => ({
          tag: child.tagName,
          blockId: child.dataset.blockId,
          layoutSourceId: child.dataset.layoutSourceId,
          text: child.textContent?.slice(0, 80),
        })),
        model: (window.FarastEditor.state.model?.sections || []).map(section => ({
          id: section.id,
          blocks: (section.blocks || []).slice(0, 12).map(block => ({ id: block.id, type: block.type })),
        })),
      },
    };
  }, sample);
  const selection = selectionProbe.canonical;
  if (!selection) throw new Error('Canonical selection adapter returned null: ' + JSON.stringify(selectionProbe.debug));

  expect(selection).toBeTruthy();
  expect(selectionProbe.debug.nativeAnchorOffset).toBe(selectionProbe.endOffset);
  expect(selectionProbe.debug.nativeFocusOffset).toBe(selectionProbe.startOffset);
  expect(selection.direction, JSON.stringify(selectionProbe.debug)).toBe('backward');
  expect(selection.offsetUnit).toBe('utf16');
  expect(selection.anchor.offset).toBeGreaterThan(selection.focus.offset);
  expect(selection.end.offset - selection.start.offset).toBe(sample.length);
  expect(selection.text).toBe(sample);
  expect(Object.prototype.hasOwnProperty.call(selection, 'range')).toBeFalsy();
  expect(selection.anchor.sectionId).toBeTruthy();

  const restored = await page.evaluate(info => {
    const ok = window.FarastEditor.restoreSelection(info);
    const nativeSelection = getSelection();
    const canonical = window.FarastEditor.getSelection();
    return {
      ok,
      direction: canonical?.direction,
      text: nativeSelection.toString(),
      anchorOffset: canonical?.anchor?.offset,
      focusOffset: canonical?.focus?.offset,
    };
  }, selection);
  expect(restored.ok).toBeTruthy();
  expect(restored.direction).toBe('backward');
  expect(restored.text).toBe(sample);
  expect(restored.anchorOffset).toBe(selection.end.offset);
  expect(restored.focusOffset).toBe(selection.start.offset);
  const directionCases = await page.evaluate(context => {
    const editorElement = document.querySelector('#pagesViewport .farast-editor');
    const candidates = [...editorElement.querySelectorAll('[data-block-id]')];
    const block = candidates.find(candidate => {
      const candidateId = candidate.dataset.layoutSourceId
        || candidate.closest('[data-layout-source-id]')?.dataset.layoutSourceId
        || candidate.dataset.blockId;
      if (candidateId !== context.blockId) return false;
      const owner = context.cellId
        ? candidate.querySelector('[data-cell-id="' + CSS.escape(context.cellId) + '"]')
        : context.itemId
          ? candidate.querySelector('[data-item-id="' + CSS.escape(context.itemId) + '"]')
          : candidate;
      return owner?.textContent?.includes(context.sample);
    });
    if (!block) throw new Error('Could not resolve canonical selection block: ' + context.blockId);
    const owner = context.cellId
      ? block.querySelector('[data-cell-id="' + CSS.escape(context.cellId) + '"]')
      : context.itemId
        ? block.querySelector('[data-item-id="' + CSS.escape(context.itemId) + '"]')
        : block;
    if (!owner) throw new Error('Could not resolve canonical nested selection owner.');
    const walker = document.createTreeWalker(owner, NodeFilter.SHOW_TEXT);
    const nodes = [];
    let node;
    while ((node = walker.nextNode())) {
      if (node.nodeValue?.length) nodes.push(node);
    }
    if (!nodes.length) throw new Error('Canonical selection owner has no text nodes.');
    const locate = offset => {
      let remaining = offset;
      for (const textNode of nodes) {
        const length = textNode.nodeValue?.length || 0;
        if (remaining <= length) return { node: textNode, offset: remaining };
        remaining -= length;
      }
      const last = nodes[nodes.length - 1];
      return { node: last, offset: last.nodeValue?.length || 0 };
    };
    const start = locate(context.startOffset);
    const end = locate(context.endOffset);
    const nativeSelection = getSelection();
    nativeSelection.setBaseAndExtent(start.node, start.offset, end.node, end.offset);
    const forward = window.FarastEditor.getSelection();
    nativeSelection.collapse(start.node, start.offset);
    const collapsed = window.FarastEditor.getSelection();
    return {
      forward: {
        direction: forward?.direction,
        anchor: forward?.anchor?.offset,
        focus: forward?.focus?.offset,
        startOffset: forward?.start?.offset,
        endOffset: forward?.end?.offset,
        text: forward?.text,
      },
      collapsed: {
        direction: collapsed?.direction,
        collapsed: collapsed?.collapsed,
        anchor: collapsed?.anchor?.offset,
        focus: collapsed?.focus?.offset,
        text: collapsed?.text,
      },
    };
  }, {
    blockId: selectionProbe.blockId,
    itemId: selectionProbe.itemId,
    cellId: selectionProbe.cellId,
    startOffset: selectionProbe.startOffset,
    endOffset: selectionProbe.endOffset,
    sample,
  });
  expect(directionCases.forward.direction).toBe('forward');
  expect(directionCases.forward.anchor).toBe(directionCases.forward.startOffset);
  expect(directionCases.forward.focus).toBe(directionCases.forward.endOffset);
  expect(directionCases.forward.endOffset - directionCases.forward.startOffset).toBe(sample.length);
  expect(directionCases.forward.text).toBe(sample);
  expect(directionCases.collapsed.direction).toBe('forward');
  expect(directionCases.collapsed.collapsed).toBeTruthy();
  expect(directionCases.collapsed.anchor).toBe(directionCases.collapsed.focus);
  expect(directionCases.collapsed.anchor).toBe(directionCases.forward.startOffset);
  expect(directionCases.collapsed.text).toBe('');

  const nestedDom = await page.evaluate(() => {
    const editorElement = document.querySelector('#pagesViewport .farast-editor');
    const section = window.FarastEditor.state.model.sections[0];
    const originalBlocks = section.blocks;
    const listModel = {
      id: 'position-list',
      type: 'list',
      items: [{ id: 'position-item', runs: [{ text: 'متن فهرست' }] }],
    };
    const tableModel = {
      id: 'position-table',
      type: 'table',
      rows: [{ cells: [{ id: 'position-cell', runs: [{ text: 'متن جدول' }] }] }],
    };
    const firstCrossModel = {
      id: 'position-cross-first',
      type: 'paragraph',
      runs: [{ text: 'ابتدا' }],
    };
    const secondCrossModel = {
      id: 'position-cross-second',
      type: 'paragraph',
      runs: [{ text: 'انتها' }],
    };
    section.blocks = [...originalBlocks, listModel, tableModel, firstCrossModel, secondCrossModel];

    const holder = document.createElement('div');
    holder.style.cssText = 'position:absolute;left:-10000px;top:0;';
    const list = document.createElement('ul');
    list.dataset.blockId = 'position-list';
    const item = document.createElement('li');
    item.dataset.itemId = 'position-item';
    item.textContent = 'متن فهرست';
    list.appendChild(item);

    const table = document.createElement('table');
    table.dataset.blockId = 'position-table';
    const tbody = document.createElement('tbody');
    const row = document.createElement('tr');
    const cell = document.createElement('td');
    cell.dataset.cellId = 'position-cell';
    cell.textContent = 'متن جدول';
    row.appendChild(cell);
    tbody.appendChild(row);
    table.appendChild(tbody);
    const crossFirst = document.createElement('p');
    crossFirst.dataset.blockId = 'position-cross-first';
    crossFirst.textContent = 'ابتدا';
    const crossSecond = document.createElement('p');
    crossSecond.dataset.blockId = 'position-cross-second';
    crossSecond.textContent = 'انتها';
    holder.append(list, table, crossFirst, crossSecond);
    editorElement.appendChild(holder);

    const selectText = element => {
      const textNode = element.firstChild;
      const nativeSelection = getSelection();
      nativeSelection.collapse(textNode, 0);
      nativeSelection.extend(textNode, textNode.nodeValue.length);
      return window.FarastEditor.getSelection();
    };
    const listSelection = selectText(item);
    const tableSelection = selectText(cell);
    const nativeSelection = getSelection();
    nativeSelection.setBaseAndExtent(crossSecond.firstChild, crossSecond.firstChild.nodeValue.length, crossFirst.firstChild, 0);
    const crossBlockSelection = window.FarastEditor.getSelection();
    const result = {
      list: {
        itemId: listSelection?.itemId,
        nestedItemId: listSelection?.start?.itemId,
        text: listSelection?.text,
      },
      table: {
        cellId: tableSelection?.cellId,
        nestedCellId: tableSelection?.start?.cellId,
        text: tableSelection?.text,
      },
      crossBlock: {
        direction: crossBlockSelection?.direction,
        anchorBlockId: crossBlockSelection?.anchor?.blockId,
        focusBlockId: crossBlockSelection?.focus?.blockId,
        startBlockId: crossBlockSelection?.start?.blockId,
        endBlockId: crossBlockSelection?.end?.blockId,
      },
    };

    getSelection()?.removeAllRanges();
    holder.remove();
    section.blocks = originalBlocks;
    return result;
  });
  expect(nestedDom.list.itemId).toBe('position-item');
  expect(nestedDom.list.nestedItemId).toBe('position-item');
  expect(nestedDom.list.text).toBe('متن فهرست');
  expect(nestedDom.table.cellId).toBe('position-cell');
  expect(nestedDom.table.nestedCellId).toBe('position-cell');
  expect(nestedDom.table.text).toBe('متن جدول');
  expect(nestedDom.crossBlock.direction).toBe('backward');
  expect(nestedDom.crossBlock.anchorBlockId).toBe('position-cross-second');
  expect(nestedDom.crossBlock.focusBlockId).toBe('position-cross-first');
  expect(nestedDom.crossBlock.startBlockId).toBe('position-cross-first');
  expect(nestedDom.crossBlock.endBlockId).toBe('position-cross-second');


  const fixture = await page.evaluate(() => {
    const phrase = 'می\u200cروم e\u0301 😀';
    const model = {
      sections: [{
        id: 'section-rtl',
        blocks: [
          { id: 'rtl-paragraph', type: 'paragraph', direction: 'rtl', runs: [{ text: phrase }] },
          { id: 'ltr-paragraph', type: 'paragraph', direction: 'ltr', runs: [{ text: 'English text' }] },
          {
            id: 'list-block',
            type: 'list',
            items: [
              { id: 'list-item-1', runs: [{ text: 'مورد اول' }] },
              { id: 'list-item-2', runs: [{ text: 'مورد دوم' }] },
            ],
          },
          {
            id: 'table-block',
            type: 'table',
            rows: [{
              cells: [
                { id: 'cell-1', runs: [{ text: 'خانه اول' }] },
                { id: 'cell-2', runs: [{ text: 'خانه دوم' }] },
              ],
            }],
          },
        ],
      }],
    };
    const api = window.FarastEditor;
    const start = api.normalizePosition({ blockId: 'rtl-paragraph', offset: -4 }, model);
    const end = api.normalizePosition({ blockId: 'rtl-paragraph', offset: 999 }, model);
    const surrogateInterior = api.normalizePosition({
      blockId: 'rtl-paragraph',
      offset: phrase.indexOf('😀') + 1,
    }, model);
    const unsupportedUnit = api.normalizePosition({
      blockId: 'rtl-paragraph',
      offset: 1,
      offsetUnit: 'grapheme',
    }, model);
    const ltr = api.normalizePosition({ blockId: 'ltr-paragraph', offset: 3 }, model);
    const listItem = api.normalizePosition({
      blockId: 'list-block',
      itemId: 'list-item-2',
      offset: 4,
    }, model);
    const tableCell = api.normalizePosition({
      blockId: 'table-block',
      cellId: 'cell-2',
      offset: 99,
    }, model);
    const listOrder = api.comparePositions(
      { blockId: 'list-block', itemId: 'list-item-1', offset: 4 },
      { blockId: 'list-block', itemId: 'list-item-2', offset: 0 },
      model,
    );
    const cellOrder = api.comparePositions(
      { blockId: 'table-block', cellId: 'cell-1', offset: 4 },
      { blockId: 'table-block', cellId: 'cell-2', offset: 0 },
      model,
    );
    const crossBlockBackward = api.normalizeRange({
      anchor: { blockId: 'table-block', cellId: 'cell-2', offset: 2 },
      focus: { blockId: 'rtl-paragraph', offset: 0 },
    }, model);
    const upstream = api.normalizePosition({
      blockId: 'rtl-paragraph',
      offset: 1,
      affinity: 'upstream',
    }, model);
    const missingBlock = api.normalizePosition({ blockId: 'missing-block', offset: 1 }, model);
    const mismatchedSection = api.normalizePosition({
      sectionId: 'missing-section',
      blockId: 'rtl-paragraph',
      offset: 1,
    }, model);
    const missingListItem = api.normalizePosition({
      blockId: 'list-block',
      itemId: 'missing-item',
      offset: 1,
    }, model);
    const missingTableCell = api.normalizePosition({
      blockId: 'table-block',
      cellId: 'missing-cell',
      offset: 1,
    }, model);
    const invalidRange = api.normalizeRange({
      anchor: { blockId: 'missing-block', offset: 0 },
      focus: { blockId: 'rtl-paragraph', offset: 0 },
    }, model);

    return {
      phraseLength: phrase.length,
      start,
      end,
      surrogateInterior,
      unsupportedUnit,
      ltr,
      listItem,
      tableCell,
      listOrder,
      cellOrder,
      crossBlockBackward,
      upstream,
      missingBlock,
      mismatchedSection,
      missingListItem,
      missingTableCell,
      invalidRange,
    };
  });

  expect(fixture.start.offset).toBe(0);
  expect(fixture.end.offset).toBe(fixture.phraseLength);
  expect(fixture.surrogateInterior.offset).toBe( 'می\u200cروم e\u0301 😀'.indexOf('😀') + 1 );
  expect(fixture.surrogateInterior.offsetUnit).toBe('utf16');
  expect(fixture.unsupportedUnit).toBeNull();
  expect(fixture.upstream.affinity).toBe('upstream');
  expect(fixture.missingBlock).toBeNull();
  expect(fixture.mismatchedSection).toBeNull();
  expect(fixture.missingListItem).toBeNull();
  expect(fixture.missingTableCell).toBeNull();
  expect(fixture.invalidRange).toBeNull();
  expect(fixture.ltr.sectionId).toBe('section-rtl');
  expect(fixture.listItem.itemId).toBe('list-item-2');
  expect(fixture.listItem.offset).toBe(4);
  expect(fixture.tableCell.cellId).toBe('cell-2');
  expect(fixture.tableCell.offset).toBe('خانه دوم'.length);
  expect(fixture.listOrder).toBe(-1);
  expect(fixture.cellOrder).toBe(-1);
  expect(fixture.crossBlockBackward.direction).toBe('backward');
  expect(fixture.crossBlockBackward.start.blockId).toBe('rtl-paragraph');
  expect(fixture.crossBlockBackward.end.blockId).toBe('table-block');
  expect(fixture.crossBlockBackward.anchor.cellId).toBe('cell-2');
});
