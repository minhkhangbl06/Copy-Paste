"use strict";
(() => {
  const heroImg = document.getElementById("hero-image");
  if (heroImg && window.GuestAPI) {
    const fallbackSrc = heroImg.getAttribute("src") || "assets/images/khach-san-da-lat.jpg";
    heroImg.addEventListener("error", () => {
      if (heroImg.getAttribute("src") !== fallbackSrc) heroImg.src = fallbackSrc;
    });
    window.GuestAPI.request("/settings/hero-image").then(data => {
      if (data && data.image_url) heroImg.src = data.image_url;
      if (data && data.alt_text) heroImg.alt = data.alt_text;
    }).catch(() => {});
  }
  const host = document.querySelector("[data-home-rooms]"), select = document.getElementById("room-type");
  if (!host) return;
  const previous = document.querySelector("[data-room-prev]"), next = document.querySelector("[data-room-next]");
  function updateCarousel() {
    if (!previous || !next) return;
    const maximum = host.scrollWidth - host.clientWidth;
    previous.hidden = next.hidden = maximum <= 1;
    previous.disabled = host.scrollLeft <= 1;
    next.disabled = maximum - host.scrollLeft <= 1;
  }
  if (previous && next) {
    function shift(direction) {
      const cardWidth = host.firstElementChild?.getBoundingClientRect().width || host.clientWidth;
      const gap = parseFloat(getComputedStyle(host).columnGap) || 0;
      host.scrollBy({ left: direction * (cardWidth + gap), behavior: window.matchMedia("(prefers-reduced-motion: reduce)").matches ? "auto" : "smooth" });
    }
    previous.addEventListener("click", () => shift(-1));
    next.addEventListener("click", () => shift(1));
    host.addEventListener("scroll", updateCarousel, { passive: true });
    host.addEventListener("keydown", event => {
      if (event.target !== host || !["ArrowLeft", "ArrowRight"].includes(event.key)) return;
      event.preventDefault(); shift(event.key === "ArrowRight" ? 1 : -1);
    });
    window.addEventListener("resize", updateCarousel);
    if (window.ResizeObserver) new ResizeObserver(updateCarousel).observe(host);
  }
  window.GuestAPI.request("/rooms").then(rooms => {
    host.replaceChildren();
    const types = new Map();
    for (const room of rooms) {
      if (room.is_active === false) continue;
      const typeName = window.GuestAPI.roomType ? window.GuestAPI.roomType(room) : (typeof room.room_type === "object" ? (room.room_type?.name || "") : room.room_type);
      if (!typeName) continue;
      const previous = types.get(typeName);
      if (!previous || Number(room.price_per_night) < Number(previous.price_per_night)) types.set(typeName, room);
    }
    for (const [type, room] of types) {
      const detail = room.room_type_detail || (typeof room.room_type === "object" ? room.room_type : null);
      const images = Array.isArray(detail?.images) ? detail.images : [];
      const primaryImg = images.find(img => img.is_primary) || images[0] || null;
      const article = document.createElement("article"); article.className = "room-card";
      if (primaryImg && primaryImg.url) {
        const media = document.createElement("figure"); media.className = "room-media";
        const photo = document.createElement("img");
        photo.src = primaryImg.url;
        photo.alt = primaryImg.alt_text || type;
        photo.loading = "lazy";
        media.append(photo);
        article.append(media);
      }
      const content = document.createElement("div"); content.className = "room-content";
      const title = document.createElement("h3"); title.textContent = type;
      const maxGuests = detail ? (detail.max_guests ?? detail.max_capacity) : null;
      const meta = detail ? [maxGuests ? maxGuests + " khách" : "", detail.area_sqm ? detail.area_sqm + " m²" : ""].filter(Boolean).join(" · ") : "";
      const metaEl = meta ? (() => { const m = document.createElement("span"); m.className = "room-meta"; m.textContent = meta; return m; })() : null;
      const descEl = detail?.description ? (() => { const d = document.createElement("p"); d.className = "room-desc"; d.textContent = detail.description; return d; })() : null;
      const price = document.createElement("p"); price.textContent = "Giá cơ bản từ " + window.GuestAPI.money(room.price_per_night) + " / đêm";

      const actions = document.createElement("div"); actions.className = "room-actions";
      const detailLink = document.createElement("a"); detailLink.className = "room-action"; detailLink.textContent = "Xem chi tiết";
      const detailTarget = new URL("pages/room-detail.html", window.GuestSession.root);
      const roomTypeId = detail?.id ?? room.room_type_id;
      if (roomTypeId) detailTarget.searchParams.set("roomTypeId", String(roomTypeId));
      else detailTarget.searchParams.set("id", String(room.id));
      detailLink.href = detailTarget.href;

      const filterLink = document.createElement("a"); filterLink.className = "room-secondary-link"; filterLink.textContent = "Tìm phòng trống";
      const filterTarget = new URL("pages/rooms.html", window.GuestSession.root); filterTarget.searchParams.set("roomType", type); filterLink.href = filterTarget.href;

      actions.append(detailLink, filterLink);
      content.append(...[title, metaEl, descEl, price, actions].filter(Boolean)); article.append(content); host.append(article);
      if (select) { const option = document.createElement("option"); option.value = type; option.textContent = type; select.append(option); }
    }
    if (!types.size) host.textContent = "Chưa có phòng trong danh mục.";
    updateCarousel();
  }).catch(error => { host.textContent = error.message; updateCarousel(); });
})();
