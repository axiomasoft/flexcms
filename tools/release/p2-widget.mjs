// Minimal single-root interactive pickup widget for P2 comparison (0 panel JS, AbortController + sequence guard).
export function mountPickupWidget(root, fetchImpl) {
  if (!root || root.dataset.widgetMounted === '1') {
    throw new Error('second_dom_owner:duplicate_mount');
  }
  root.dataset.widgetMounted = '1';

  let latestSeq = 0;
  let activeController = null;
  let activeRequestKey = null;
  let listenerCount = 1;
  const completedKeys = new Set();

  const onSubmit = async (event) => {
    if (event && typeof event.preventDefault === 'function') {
      event.preventDefault();
    }
    const form = root.querySelector('form');
    const idempotencyKey = form.idempotencyKey;
    if (completedKeys.has(idempotencyKey) || activeRequestKey === idempotencyKey) {
      return { deduplicated: true, applied: false };
    }
    activeRequestKey = idempotencyKey;
    const seq = ++latestSeq;
    if (activeController) {
      activeController.abort();
    }
    activeController = new AbortController();

    const response = await fetchImpl({
      seq,
      district: form.district,
      limit: form.limit,
      idempotencyKey,
      signal: activeController.signal,
    });

    if (seq !== latestSeq || root.dataset.widgetMounted !== '1') {
      return { staleIgnored: true, seq, latestSeq, applied: false };
    }

    completedKeys.add(idempotencyKey);
    activeRequestKey = null;
    root.dataset.renderedSeq = String(seq);
    root.dataset.renderedDistrict = response.district;
    root.dataset.renderedLimit = String(response.limit);
    return { applied: true, seq, response };
  };

  root.addEventListener('submit', onSubmit);

  return {
    submit: onSubmit,
    getListenerCount: () => listenerCount,
    unmount: () => {
      if (activeController) {
        activeController.abort();
      }
      root.removeEventListener('submit', onSubmit);
      listenerCount = 0;
      delete root.dataset.widgetMounted;
    },
  };
}
