// ==UserScript==
// @name         Highwire Article PDF & BibTeX Collector
// @namespace    https://example.local/personal-automation
// @version      0.4.0
// @description  Collects .highwire-cite-linked-title links, visits each article, triggers PDF download, and saves <pdf-name>.bib.
// @match        *://*/*
// @grant        GM_getValue
// @grant        GM_setValue
// @grant        GM_deleteValue
// @grant        GM_download
// @grant        GM_registerMenuCommand
// @grant        window.close
// @run-at       document-idle
// ==/UserScript==

(async function () {
  'use strict';

  const QUEUE_KEY = 'hw_pdf_queue_v1';
  const ACTIVE_ITEM_KEY = 'hw_pdf_active_item_v1';

  // Adjust delays (in milliseconds) to keep pacing natural
  const MIN_DELAY_MS = 10000;
  const MAX_DELAY_MS = 30000;

  // Set to true if you also want a <pdf-name>.txt dump of body textContent
  const SAVE_PAGE_TEXT = false;

  const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
  const randomDelay = () =>
    Math.floor(Math.random() * (MAX_DELAY_MS - MIN_DELAY_MS + 1)) + MIN_DELAY_MS;

  function hasCloudflareChallenge() {
    const text = document.body ? document.body.innerText : '';
    return Boolean(
      document.querySelector(
        '#challenge-running, #challenge-form, .cf-turnstile, iframe[src*="challenges.cloudflare.com"]'
      ) ||
      /verify you are human|checking your browser before accessing|cf-browser-verification/i.test(text)
    );
  }

  async function waitIfChallenged() {
    while (hasCloudflareChallenge()) {
      console.warn('[HW Script] Cloudflare challenge detected. Pausing until solved manually...');
      await sleep(3000);
    }
  }

  function sanitizeFilename(name) {
    return name
      .replace(/[\\/:*?"<>|]+/g, '_')
      .replace(/\s+/g, ' ')
      .trim()
      .slice(0, 140);
  }

  function getPdfBaseName(pdfUrl, fallbackTitle) {
    try {
      const parsed = new URL(pdfUrl, window.location.href);
      const lastSegment = decodeURIComponent(parsed.pathname.split('/').pop() || '');
      const stripped = lastSegment.replace(/\.pdf$/i, '').trim();
      if (stripped) {
        return sanitizeFilename(stripped);
      }
    } catch (_) {
      // Fall back to article title if URL parsing fails
    }
    return sanitizeFilename(fallbackTitle || 'article');
  }

  function findPdfLink() {
    const candidates = Array.from(document.querySelectorAll('a[href]'));
    return candidates.find((a) => {
      const href = a.getAttribute('href') || '';
      const text = (a.textContent || '').trim();
      return /\.pdf($|\?|#)/i.test(href) || /\bpdf\b/i.test(text);
    });
  }

  function findBibtexUrl() {
    const link = document.querySelector('.bibtext .hw-download-citation-link[href]');
    if (!link) return null;
    return new URL(link.getAttribute('href'), window.location.href).href;
  }

  function saveTextAsFile(content, filename, mimeType = 'text/plain;charset=utf-8') {
    const blob = new Blob([content], { type: mimeType });
    const blobUrl = URL.createObjectURL(blob);

    const link = document.createElement('a');
    link.href = blobUrl;
    link.download = filename;
    link.rel = 'noopener';
    document.body.appendChild(link);
    link.click();
    link.remove();

    setTimeout(() => URL.revokeObjectURL(blobUrl), 60000);
  }

  async function triggerPdfDownload(pdfUrl, suggestedBaseName) {
    await sleep(randomDelay());
    document.querySelector('.tabs li.last a').click();
  }

  async function downloadBibtexForPdf(pdfUrl, fallbackTitle) {
    await sleep(randomDelay());
    const bibUrl = findBibtexUrl();
    if (!bibUrl) {
      console.warn('[HW Script] No BibTeX link found on:', window.location.href);
      return;
    }

    const baseName = getPdfBaseName(pdfUrl, fallbackTitle);
    const bibFilename = `${baseName}.txt`;

    try {
      const response = await fetch(bibUrl, { credentials: 'include' });
      if (!response.ok) {
        throw new Error(`HTTP ${response.status}`);
      }
      const bibText = await response.text();
      saveTextAsFile(bibText, bibFilename, 'application/x-bibtex;charset=utf-8');
      console.log('[HW Script] Saved BibTeX as:', bibFilename);
    } catch (err) {
      console.warn('[HW Script] Failed to fetch BibTeX:', err);
    }
  }

  function downloadPageText(pdfUrl, fallbackTitle) {
    const baseName = getPdfBaseName(pdfUrl, fallbackTitle);
    const txtFilename = `${baseName}.txt`;
    const pageText = document.body ? document.body.textContent : '';
    saveTextAsFile(pageText, txtFilename, 'text/plain;charset=utf-8');
    console.log('[HW Script] Saved page text as:', txtFilename);
  }

  async function processNextFromQueue() {
    const queue = await GM_getValue(QUEUE_KEY, []);
    if (!Array.isArray(queue) || queue.length === 0) {
      await GM_deleteValue(QUEUE_KEY);
      await GM_deleteValue(ACTIVE_ITEM_KEY);
      console.log('[HW Script] Queue finished.');
      return;
    }

    const nextItem = queue.shift();
    await GM_setValue(QUEUE_KEY, queue);
    await GM_setValue(ACTIVE_ITEM_KEY, nextItem);

    const delay = randomDelay();
    console.log(
      `[HW Script] Waiting ${delay} ms before opening next article (${queue.length} remaining): ${nextItem.url}`
    );
    await sleep(delay);

    window.open(nextItem.url, '_blank', 'noopener');
  }

  async function handleArticleTab() {
    const activeItem = await GM_getValue(ACTIVE_ITEM_KEY, null);
    if (!activeItem || !activeItem.url) return false;

    const currentHref = window.location.href.split('#')[0];
    const targetHref = activeItem.url.split('#')[0];
    if (currentHref !== targetHref) return false;

    await waitIfChallenged();

    const pdfLink = findPdfLink();
    if (pdfLink) {
      const pdfUrl = new URL(pdfLink.getAttribute('href'), window.location.href).href;
      const baseName = getPdfBaseName(
        pdfUrl,
        activeItem.title || document.querySelector('h1')?.textContent?.trim() || 'article'
      );

      console.log('[HW Script] Found PDF link:', pdfUrl);
      await Promise.all([
        downloadBibtexForPdf(pdfUrl, baseName),
        triggerPdfDownload(pdfUrl, baseName)
      ]);

      if (SAVE_PAGE_TEXT) {
        downloadPageText(pdfUrl, baseName);
      }
    } else {
      console.warn('[HW Script] No PDF link found on:', window.location.href);
    }

    await GM_deleteValue(ACTIVE_ITEM_KEY);

    const waitAfterDownload = randomDelay();
    console.log(`[HW Script] Waiting ${waitAfterDownload} ms before closing tab and continuing queue...`);
    await sleep(waitAfterDownload);

    await processNextFromQueue();
    try {
      window.close();
    } catch (_) {
      // Browsers may block window.close() depending on how the tab was opened
    }
    return true;
  }

  async function collectAndStartQueue() {
    const links = Array.from(document.querySelectorAll('.issue-toc-section a.highwire-cite-linked-title[href]'));
    const items = links
      .map((a) => ({
        url: new URL(a.getAttribute('href'), window.location.href).href,
        title: (a.textContent || '').trim()
      }))
      .filter((item, idx, arr) => arr.findIndex((x) => x.url === item.url) === idx);

    if (items.length === 0) {
      console.warn('[HW Script] No links with class "highwire-cite-linked-title" found on this page.');
      alert('No links with class "highwire-cite-linked-title" found on this page.');
      return;
    }

    console.log(`[HW Script] Queued ${items.length} article links.`);
    await GM_setValue(QUEUE_KEY, items);
    await processNextFromQueue();
  }

  async function resetQueue() {
    await GM_deleteValue(QUEUE_KEY);
    await GM_deleteValue(ACTIVE_ITEM_KEY);
    console.log('[HW Script] Queue cleared.');
    alert('HW PDF Queue cleared.');
  }

  if (typeof GM_registerMenuCommand === 'function') {
    GM_registerMenuCommand('Start HW PDF Queue', collectAndStartQueue);
    GM_registerMenuCommand('Clear HW PDF Queue', resetQueue);
  }

  // --- Main Execution ---
  await waitIfChallenged();
  await handleArticleTab();
})();
