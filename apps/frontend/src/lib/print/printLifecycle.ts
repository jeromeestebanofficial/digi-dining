const DEFAULT_PRINT_FALLBACK_MS = 1800;

function waitForNextFrame(): Promise<void> {
  return new Promise((resolve) => {
    requestAnimationFrame(() => resolve());
  });
}

function waitForAfterPrint(fallbackMs: number): Promise<void> {
  return new Promise((resolve) => {
    let done = false;
    let timeoutId: ReturnType<typeof setTimeout> | null = null;

    const finish = () => {
      if (done) return;
      done = true;
      window.removeEventListener('afterprint', onAfterPrint);
      if (timeoutId) clearTimeout(timeoutId);
      resolve();
    };

    const onAfterPrint = () => finish();

    window.addEventListener('afterprint', onAfterPrint, { once: true });
    timeoutId = setTimeout(finish, fallbackMs);
  });
}

/**
 * Keep print content mounted long enough for mobile/tablet print snapshots.
 */
export async function runPrintLifecycle(fallbackMs = DEFAULT_PRINT_FALLBACK_MS): Promise<void> {
  if (typeof window === 'undefined') return;

  // Give the browser two paints to flush newly-mounted print DOM.
  await waitForNextFrame();
  await waitForNextFrame();

  const done = waitForAfterPrint(fallbackMs);
  window.print();
  await done;
}

