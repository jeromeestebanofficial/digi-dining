/**
 * Short kitchen KDS tones via Web Audio API (no asset files).
 * May require a prior user gesture on some browsers before audio unlocks.
 */

let speechQueue: string[] = [];
let speakingNow = false;
let voicePrimed = false;

function playTone(freq: number, startAt: number, duration: number, gain = 0.08): void {
  if (typeof window === 'undefined') return;
  try {
    const ctx = new AudioContext();
    const osc = ctx.createOscillator();
    const g = ctx.createGain();
    osc.type = 'sine';
    osc.frequency.setValueAtTime(freq, ctx.currentTime + startAt);
    g.gain.setValueAtTime(0, ctx.currentTime + startAt);
    g.gain.linearRampToValueAtTime(gain, ctx.currentTime + startAt + 0.02);
    g.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + startAt + duration);
    osc.connect(g);
    g.connect(ctx.destination);
    osc.start(ctx.currentTime + startAt);
    osc.stop(ctx.currentTime + startAt + duration + 0.05);
    osc.onended = () => void ctx.close();
  } catch {
    /* ignore */
  }
}

/** New ticket landed in the kitchen queue. */
export function playKdsNewOrderChime(): void {
  playTone(880, 0, 0.12, 0.09);
  playTone(1174, 0.1, 0.14, 0.08);
}

/** Order bumped to done (served) or advance step. */
export function playKdsBumpSound(): void {
  playTone(523, 0, 0.18, 0.1);
  playTone(659, 0.08, 0.2, 0.07);
}

function primeVoices(): void {
  if (typeof window === 'undefined') return;
  const synth = window.speechSynthesis;
  if (!synth || voicePrimed) return;
  voicePrimed = true;
  synth.getVoices();
  if (typeof synth.onvoiceschanged !== 'undefined') {
    synth.onvoiceschanged = () => {
      synth.getVoices();
    };
  }
}

function pickVoice(synth: SpeechSynthesis): SpeechSynthesisVoice | null {
  const voices = synth.getVoices();
  if (!voices.length) return null;
  return (
    voices.find((v) => v.lang?.toLowerCase().startsWith('en') && /female|samantha|google uk|zira/i.test(v.name)) ??
    voices.find((v) => v.lang?.toLowerCase().startsWith('en')) ??
    voices[0] ??
    null
  );
}

function speakNext(): void {
  if (typeof window === 'undefined') return;
  const synth = window.speechSynthesis;
  if (!synth || speakingNow) return;
  const phrase = speechQueue.shift();
  if (!phrase) return;

  speakingNow = true;
  const utter = new SpeechSynthesisUtterance(phrase);
  const voice = pickVoice(synth);
  if (voice) utter.voice = voice;
  utter.rate = 1;
  utter.pitch = 1;
  utter.volume = 1;
  utter.onend = () => {
    speakingNow = false;
    speakNext();
  };
  utter.onerror = () => {
    speakingNow = false;
    speakNext();
  };
  synth.speak(utter);
}

/**
 * Spoken bump announcement for KDS, e.g. "Order #0010 is ready."
 * Queues naturally so rapid bumps can announce many times.
 */
export function announceKdsOrderReady(orderNumber: string): void {
  if (typeof window === 'undefined') return;
  const cleaned = orderNumber.trim().replace(/^#/, '');
  if (!cleaned) return;
  const spokenNumber = (() => {
    const hyphenIdx = cleaned.lastIndexOf('-');
    if (hyphenIdx >= 0 && hyphenIdx < cleaned.length - 1) {
      const tail = cleaned.slice(hyphenIdx + 1).trim();
      return tail || cleaned;
    }
    return cleaned.length > 4 ? cleaned.slice(-4) : cleaned;
  })();
  primeVoices();
  // Keep queue bounded to avoid runaway speech backlog in rush hour.
  if (speechQueue.length > 12) {
    speechQueue = speechQueue.slice(-8);
  }
  speechQueue.push(`Order number ${spokenNumber} is ready.`);
  speakNext();
}
