// Svelte action: fires 'intersect' when element enters the viewport.
// Usage: <div use:intersection on:intersect={loadMore}>

export function intersection(node: HTMLElement, options: IntersectionObserverInit = {}) {
  const observer = new IntersectionObserver(([entry]) => {
    if (entry.isIntersecting) {
      node.dispatchEvent(new CustomEvent('intersect'));
    }
  }, options);

  observer.observe(node);

  return {
    destroy() {
      observer.disconnect();
    }
  };
}
