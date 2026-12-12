// Svelte action: fires a 'clickoutside' event when user clicks outside the element.
// Usage: <div use:clickOutside on:clickoutside={close}>

export function clickOutside(node: HTMLElement) {
  const handler = (event: MouseEvent) => {
    if (!node.contains(event.target as Node)) {
      node.dispatchEvent(new CustomEvent('clickoutside'));
    }
  };

  document.addEventListener('click', handler, true);

  return {
    destroy() {
      document.removeEventListener('click', handler, true);
    }
  };
}
