export type ConsoleErrorEntry = {
  message: string;
  source?: string;
  line?: number;
  col?: number;
  time: string;
  type: 'error' | 'unhandledrejection';
};

const MAX = 5;
const buffer: ConsoleErrorEntry[] = [];

function push(entry: ConsoleErrorEntry) {
  buffer.push(entry);
  while (buffer.length > MAX) buffer.shift();
}

/** Call once from the feedback FAB onMount (browser only). */
export function installConsoleErrorCapture(): void {
  if (typeof window === 'undefined') return;

  const prevOnError = window.onerror;
  window.onerror = (message, source, line, col, _err) => {
    push({
      message: String(message),
      source: source ?? undefined,
      line: line ?? undefined,
      col: col ?? undefined,
      time: new Date().toISOString(),
      type: 'error',
    });
    if (typeof prevOnError === 'function') {
      return prevOnError.call(window, message, source, line, col, _err);
    }
    return false;
  };

  window.addEventListener(
    'unhandledrejection',
    (ev: PromiseRejectionEvent) => {
      const reason = ev.reason;
      const message =
        reason instanceof Error
          ? reason.message
          : typeof reason === 'string'
            ? reason
            : JSON.stringify(reason);
      push({
        message,
        time: new Date().toISOString(),
        type: 'unhandledrejection',
      });
    },
    { passive: true },
  );
}

export function getRecentConsoleErrors(): ConsoleErrorEntry[] {
  return [...buffer];
}
