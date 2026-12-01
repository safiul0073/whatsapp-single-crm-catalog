/**
 * Drawer Component
 * Handles opening and closing of side drawers/panels.
 */

const ACTIVE_SELECTOR = ".drawer.active, .drawer-left.active, .drawer-bottom.active";

/** Drawers in the order they were opened, so stacked drawers close top-first. */
const openStack = [];

/**
 * Returns the most recently opened drawer that is still open.
 * @returns {HTMLElement|null}
 */
export function topDrawer() {
  for (let i = openStack.length - 1; i >= 0; i -= 1) {
    if (openStack[i].classList.contains("active")) {
      return openStack[i];
    }
  }
  return document.querySelector(ACTIVE_SELECTOR);
}

/**
 * Hides the overlay and unlocks page scroll once no drawer is open.
 */
function syncOverlay() {
  if (document.querySelector(ACTIVE_SELECTOR)) {
    return;
  }
  document.getElementById("drawerOverlay")?.classList.remove("active");
  document.body.classList.remove("overflow-hidden");
}

/**
 * Closes one drawer, leaving any other open drawer (e.g. the one underneath) in place.
 * @param {HTMLElement|null} drawer
 */
export function closeDrawer(drawer) {
  if (!drawer) {
    return;
  }
  drawer.classList.remove("active");
  const index = openStack.indexOf(drawer);
  if (index !== -1) {
    openStack.splice(index, 1);
  }
  syncOverlay();
}

/**
 * Opens a drawer by its ID.
 * @param {string} drawerId
 */
export function openDrawer(drawerId) {
  const drawer = document.getElementById(drawerId);
  let drawerOverlay = document.getElementById("drawerOverlay");

  // Create overlay if it doesn't exist
  if (!drawerOverlay) {
    drawerOverlay = document.createElement("div");
    drawerOverlay.id = "drawerOverlay";
    drawerOverlay.className = "drawer-overlay";
    document.body.appendChild(drawerOverlay);
  }

  if (drawer) {
    drawer.classList.add("active");
    const index = openStack.indexOf(drawer);
    if (index !== -1) {
      openStack.splice(index, 1);
    }
    openStack.push(drawer);
    drawerOverlay.classList.add("active");
    document.body.classList.add("overflow-hidden");
  } else {
    console.warn(`Drawer with ID '${drawerId}' not found.`);
  }
}

/**
 * Closes all active drawers.
 */
export function closeAllDrawers() {
  document.querySelectorAll(ACTIVE_SELECTOR).forEach((d) => {
    d.classList.remove("active");
  });
  openStack.length = 0;
  syncOverlay();
}

/* 
  Initialize event listeners when DOM is ready 
  This pattern mimics toast.js where it self-initializes its global listeners
*/
document.addEventListener("DOMContentLoaded", () => {
  document.addEventListener("click", (e) => {
    // 1. Open Drawer Trigger
    const drawerTrigger = e.target.closest("[data-drawer-trigger]");
    if (drawerTrigger) {
      // Prevent default mostly if it's an anchor tag
      if (drawerTrigger.tagName === "A") e.preventDefault();

      const targetId = drawerTrigger.dataset.drawerTrigger;
      if (drawerTrigger.dataset.drawerProvider) {
        const drawer = document.getElementById(targetId);
        if (drawer) {
          drawer.dataset.openProvider = drawerTrigger.dataset.drawerProvider;
        }
      }
      openDrawer(targetId);
      return;
    }

    // 2. Close Drawer Trigger (Button within drawer)
    const closeButton = e.target.closest("[data-drawer-close]");
    if (closeButton) {
      closeDrawer(closeButton.closest(".drawer, .drawer-left, .drawer-bottom") ?? topDrawer());
      return;
    }

    // 3. Overlay click closes only the top drawer (also covers a server-rendered overlay)
    if (e.target.id === "drawerOverlay") {
      closeDrawer(topDrawer());
    }
  });
});
