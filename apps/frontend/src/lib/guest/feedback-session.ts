const PREFIX = 'digidining_guest_feedback_v1:';

/** PRD: post-order feedback rate-limited per table session. */
export function hasSubmittedFeedback(sessionKey: string): boolean {
  try {
    return localStorage.getItem(`${PREFIX}${sessionKey}`) === '1';
  } catch {
    return false;
  }
}

export function markFeedbackSubmitted(sessionKey: string): void {
  try {
    localStorage.setItem(`${PREFIX}${sessionKey}`, '1');
  } catch {
    /* ignore */
  }
}
