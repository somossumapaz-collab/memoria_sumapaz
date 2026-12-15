// Injects a small bridge into the page so Playwright can request a tabCapture streamId
(() => {
  window.addEventListener('message', (ev) => {
    if (ev.source !== window || !ev.data || ev.data.type !== 'SUMAPAZ_REQ_TAB_CAPTURE') return;
    chrome.runtime.sendMessage({ type: 'GET_TAB_STREAM_ID' }, (resp) => {
      window.postMessage({ type: 'SUMAPAZ_RESP_TAB_CAPTURE', ...(resp || {}) }, '*');
    });
  });
})();
