// ==UserScript==
// @name         Highwire Article PDF Collector
// @namespace    https://example.local/personal-automation
// @version      0.2.0
// @description  Collects .highwire-cite-linked-title links, visits each article, and downloads PDFs with a random delay.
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
  const MIN_DELAY_MS = 3000;
  const MAX_DELAY_MS = 8000;

  const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
  const randomDelay = () =>
    Math.floor(Math.random() * (MAX_DELAY_MS - MIN_DELAY_MS + 1)) + MIN_DELAY_MS;

  function hasCloudflareChallenge() {
    const text = document.body ? document.body.innerText : '';
    return Boolean(
      document.querySelector('#challenge-running, #challenge-form, .cf-turnstile, iframe[src*="challenges.cloudflare.com"]') ||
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

  function findPdfLink() {
    const candidates = Array.from(document.querySelectorAll('a[href]'));
    return candidates.find((a) => {
      const href = a.getAttribute('href') || '';
      const text = (a.textContent || '').trim();
      return /\.pdf($|\?|#)/i.test(href) || /\bpdf\b/i.test(text);
    });
  }

  function getFilename() {
    let t = document.querySelector('h1#page-title').textContent.substring(0, 50);
    t += ' - ' + document.querySelector('.highwire-cite-metadata-journal').textContent;
    t += ' ' + document.querySelector('.highwire-cite-metadata-date').textContent;
    t += ' ' + document.querySelector('.highwire-cite-metadata-volume').textContent;
    t += ' ' + document.querySelector('.highwire-cite-metadata-issue').textContent;
    t += ' ' + document.querySelector('.highwire-cite-metadata-doi').textContent.replace('https://doi.org/', '');
    return t + '.pdf';
  }

  function triggerDownload(pdfUrl, suggestedBaseName) {
    const cleanBase = sanitizeFilename(suggestedBaseName || 'document');
    const filename = cleanBase.toLowerCase().endsWith('.pdf') ? cleanBase : `${cleanBase}.pdf`;

    const urlObj = new URL(pdfUrl, window.location.href);
    const sameOrigin = urlObj.origin === window.location.origin;

    // 1. If same-origin, try anchor with download attribute first
    if (sameOrigin) {
      const tempLink = document.createElement('a');
      tempLink.href = urlObj.href;
      tempLink.download = filename;
      tempLink.rel = 'noopener';
      document.body.appendChild(tempLink);
      tempLink.click();
      tempLink.remove();
      return;
    }

    // 2. For cross-origin PDFs, GM_download respects custom filenames better than `a.download`
    if (typeof GM_download === 'function') {
      GM_download({
        url: urlObj.href,
        name: filename,
        onerror: (err) => {
          console.warn('[HW Script] GM_download failed, falling back to click:', err);
          const fallback = document.createElement('a');
          fallback.href = urlObj.href;
          fallback.target = '_blank';
          fallback.rel = 'noopener';
          document.body.appendChild(fallback);
          fallback.click();
          fallback.remove();
        }
      });
      return;
    }

    // 3. Fallback click
    const link = document.createElement('a');
    link.href = urlObj.href;
    link.download = filename;
    document.body.appendChild(link);
    link.click();
    link.remove();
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
    console.log(`[HW Script] Waiting ${delay} ms before opening next article (${queue.length} remaining): ${nextItem.url}`);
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
      const titleForFile =
        activeItem.title ||
        document.querySelector('h1')?.textContent?.trim() ||
        'article';

      console.log('[HW Script] Found PDF link:', pdfUrl);
      triggerDownload(pdfUrl, titleForFile);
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
    const links = Array.from(document.querySelectorAll('a.highwire-cite-linked-title[href]'));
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

  // Register menu commands in Violentmonkey
  if (typeof GM_registerMenuCommand === 'function') {
    GM_registerMenuCommand('Start HW PDF Queue', collectAndStartQueue);
    GM_registerMenuCommand('Clear HW PDF Queue', resetQueue);
  }

  // --- Main Execution ---
  await waitIfChallenged();
  await handleArticleTab();
})();
