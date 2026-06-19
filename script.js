/* =========================================
   LIMPA MAIS — script.js
   ========================================= */

// Detectar dispositivo móvel (largura ou toque)
const isMobile = window.innerWidth <= 768 || ('ontouchstart' in window) || (navigator.maxTouchPoints > 0);
let lenis;

if (!isMobile) {
  lenis = new Lenis({
    duration: 1.2,
    easing: (t) => Math.min(1, 1.001 - Math.pow(2, -10 * t)),
    smoothWheel: true,
    smoothTouch: false
  });

  function raf(time) {
    lenis.raf(time);
    requestAnimationFrame(raf);
  }
  requestAnimationFrame(raf);
}

// ── Navbar scroll effect ──
const navbar = document.getElementById('navbar');
if (lenis) {
  lenis.on('scroll', (e) => {
    navbar.classList.toggle('scrolled', e.scroll > 20);
  });
} else {
  window.addEventListener('scroll', () => {
    const scrollTop = window.scrollY || document.documentElement.scrollTop;
    navbar.classList.toggle('scrolled', scrollTop > 20);
  }, { passive: true });
}

// ── Modal refs ──
const productModal     = document.getElementById('productModal');
const modalClose       = document.getElementById('modalClose');
const modalImg         = document.getElementById('modalImg');
const modalCat         = document.getElementById('modalCat');
const modalTitle       = document.getElementById('modalTitle');
const modalBrandSlider = document.getElementById('modalBrandSlider');
const modalWaBtn       = document.getElementById('modalWaBtn');
const modalBrandSliderContainer = document.getElementById('modalBrandSliderContainer');
const modalProductDetails       = document.getElementById('modalProductDetails');

// ── Open modal from static card (reads data-* attributes) ──
const openModalFromCard = (card) => {
  if (!card) return;

  const img   = card.getAttribute('data-image') || '';
  const cat   = card.getAttribute('data-category') || '';
  const title = card.getAttribute('data-title') || '';

  let catalog = [];
  try { catalog = JSON.parse(card.getAttribute('data-brand-catalog') || '[]'); } catch (e) {}

  modalImg.style.backgroundImage = `url('${img}')`;
  modalCat.textContent   = cat;
  modalTitle.textContent = title;

  // Garantir a exibição do slider de marcas e ocultar detalhes específicos de produtos avulsos
  if (modalBrandSliderContainer) modalBrandSliderContainer.style.display = 'block';
  if (modalProductDetails) modalProductDetails.style.display = 'none';

  if (catalog.length > 0) {
    modalBrandSlider.innerHTML = catalog.map(brand => `
      <div class="brand-slide">
        <div class="brand-slide-name">${brand.brand}</div>
        <ul class="brand-slide-list">
          ${brand.products.map(p => `<li>${p}</li>`).join('')}
        </ul>
      </div>
    `).join('');
  } else {
    modalBrandSlider.innerHTML = `<div style="padding:24px;color:#555;">Consulte disponibilidade pelo WhatsApp!</div>`;
  }

  const waMsg = encodeURIComponent(`Olá! Tenho interesse na linha ${title}.`);
  modalWaBtn.href = `https://wa.me/5574999804976?text=${waMsg}`;

  productModal.classList.add('open');
  document.body.style.overflow = 'hidden';
};

// ── Open modal from admin product object (localStorage / SQLite API) ──
const openModalFromProduct = (product) => {
  if (!product) return;

  modalImg.style.backgroundImage = `url('${product.image_url || ''}')`;
  modalCat.textContent   = product.category || '';
  modalTitle.textContent = product.name || '';

  // Ocultar slider de marcas e exibir os detalhes premium do produto individual
  if (modalBrandSliderContainer) modalBrandSliderContainer.style.display = 'none';
  if (modalProductDetails) modalProductDetails.style.display = 'flex';

  const price    = parseFloat(product.price || 0).toFixed(2).replace('.', ',');
  const inStock  = parseInt(product.stock || 0) > 0;
  const stockClass = inStock ? 'in-stock' : 'out-of-stock';
  const stockTxt = inStock ? 'Em estoque' : 'Sem estoque';

  modalProductDetails.innerHTML = `
    <div class="modal-meta-row">
      <div class="modal-meta-card">
        <span class="modal-meta-label">Preço Unitário</span>
        <span class="modal-meta-value">R$ ${price}</span>
      </div>
      <div class="modal-meta-card">
        <span class="modal-meta-label">Disponibilidade</span>
        <div class="stock-badge ${stockClass}">
          <span class="stock-dot"></span>
          <span>${stockTxt}</span>
        </div>
      </div>
    </div>
    <div class="modal-description-block">
      <span class="modal-description-title">Sobre o Produto</span>
      <p class="modal-description-text">${product.description || 'Fórmula profissional de altíssima eficiência e rendimento.'}</p>
    </div>
  `;

  const waMsg = encodeURIComponent(`Olá! Tenho interesse no produto: ${product.name}`);
  modalWaBtn.href = `https://wa.me/5574999804976?text=${waMsg}`;

  productModal.classList.add('open');
  document.body.style.overflow = 'hidden';
};

// ── Close modal ──
const closeModal = () => {
  productModal.classList.remove('open');
  document.body.style.overflow = '';
};

modalClose.addEventListener('click', closeModal);
window.addEventListener('click', (e) => {
  if (e.target === productModal) closeModal();
});

// ── Reveal on scroll (IntersectionObserver) — declared early for reuse ──
const revealObserver = new IntersectionObserver((entries) => {
  entries.forEach((entry, i) => {
    if (entry.isIntersecting) {
      setTimeout(() => entry.target.classList.add('visible'), i * 80);
      revealObserver.unobserve(entry.target);
    }
  });
}, { threshold: 0.12 });

document.querySelectorAll('.reveal').forEach(el => revealObserver.observe(el));

// ── Lazy Loading para Imagens de Fundo (Background Images) ──
const lazyBgObserver = new IntersectionObserver((entries) => {
  entries.forEach(entry => {
    if (entry.isIntersecting) {
      const el = entry.target;
      const bg = el.getAttribute('data-bg');
      if (bg) {
        el.style.backgroundImage = `url('${bg}')`;
      }
      lazyBgObserver.unobserve(el);
    }
  });
}, { rootMargin: '100px' });

// Observar os elementos estáticos já presentes no HTML
document.querySelectorAll('.lazy-bg').forEach(el => lazyBgObserver.observe(el));

// ── Load & render products ──
// Fetch products from the SQLite DB via PHP API.
// If there are products, show them. Otherwise, bind click events to the static cards.
document.addEventListener('DOMContentLoaded', async () => {
  const grid = document.querySelector('.produtos-grid');
  if (!grid) return;

  let adminProducts = [];
  try {
    const res = await fetch('api/products.php');
    if (res.ok) {
      adminProducts = await res.json();
    }
  } catch (e) {
    console.error('Erro ao buscar produtos da API:', e);
  }

  if (adminProducts && adminProducts.length > 0) {
    // Remove the hardcoded static category cards
    [...grid.querySelectorAll('.produto-card:not(.cta-card)')].forEach(c => c.remove());
    const ctaCard = grid.querySelector('.cta-card');
    const defaultImg = 'https://images.unsplash.com/photo-1584813470613-5b1c1cad3d69.avif';

    // Exibir no máximo 9 produtos na Home
    const featuredProducts = adminProducts.slice(0, 9);

    featuredProducts.forEach(product => {
      const img  = product.image_url || defaultImg;
      const desc = product.description
        ? product.description.substring(0, 90) + (product.description.length > 90 ? '…' : '')
        : '';

      const card = document.createElement('div');
      card.className = 'produto-card reveal';
      card.innerHTML = `
        <div class="produto-img lazy-bg" data-bg="${img}"></div>
        <div class="produto-info">
          <span class="produto-cat">${product.category}</span>
          <h3>${product.name}</h3>
          ${desc ? `<p>${desc}</p>` : ''}
          <p style="font-weight:700;color:var(--primary);margin-top:10px;font-size:1.1em;">
            R$ ${parseFloat(product.price || 0).toFixed(2).replace('.', ',')}
          </p>
          <button class="btn-card" style="margin-top:14px;border:none;background:none;cursor:pointer;">Ver detalhes →</button>
        </div>
      `;
      card.style.cursor = 'pointer';
      card.addEventListener('click', () => openModalFromProduct(product));

      if (ctaCard) {
        ctaCard.insertAdjacentElement('beforebegin', card);
      } else {
        grid.appendChild(card);
      }
    });

    // Observe new cards for reveal animation
    grid.querySelectorAll('.reveal:not(.visible)').forEach(el => revealObserver.observe(el));
    // Observe dynamic background images for lazy loading
    grid.querySelectorAll('.lazy-bg').forEach(el => lazyBgObserver.observe(el));

  } else {
    // No admin products — bind clicks to static hardcoded category cards
    document.querySelectorAll('.produto-card:not(.cta-card)').forEach(card => {
      card.style.cursor = 'pointer';
      card.addEventListener('click', () => openModalFromCard(card));
    });
  }
});

// ── Hamburger menu ──
const hamburger = document.getElementById('hamburger');
const navLinks  = document.getElementById('navLinks');

hamburger.addEventListener('click', () => {
  navLinks.classList.toggle('open');
  const spans = hamburger.querySelectorAll('span');
  spans[0].style.transform = navLinks.classList.contains('open') ? 'rotate(45deg) translate(5px,5px)' : '';
  spans[1].style.opacity   = navLinks.classList.contains('open') ? '0' : '1';
  spans[2].style.transform = navLinks.classList.contains('open') ? 'rotate(-45deg) translate(5px,-5px)' : '';
});

// Fechar menu ao clicar num link
navLinks.querySelectorAll('a').forEach(link => {
  link.addEventListener('click', () => {
    navLinks.classList.remove('open');
    hamburger.querySelectorAll('span').forEach(s => { s.style.transform = ''; s.style.opacity = '1'; });
  });
});

// ── Active nav link highlight on scroll ──
const sections = document.querySelectorAll('section[id], .hero[id]');
const navItems = document.querySelectorAll('.nav-links a');

const navObserver = new IntersectionObserver((entries) => {
  entries.forEach(entry => {
    if (entry.isIntersecting) {
      const id = entry.target.getAttribute('id');
      navItems.forEach(a => {
        a.classList.toggle('active', a.getAttribute('href') === `#${id}`);
      });
    }
  });
}, { root: null, rootMargin: '-20% 0px -60% 0px', threshold: 0 });

sections.forEach(section => navObserver.observe(section));

// ── Smooth scroll for anchor links ──
document.querySelectorAll('a[href^="#"]').forEach(a => {
  a.addEventListener('click', e => {
    const target = document.querySelector(a.getAttribute('href'));
    if (target) {
      e.preventDefault();
      if (lenis) {
        lenis.scrollTo(target);
      } else {
        const navbarEl = document.getElementById('navbar');
        const navbarHeight = navbarEl ? navbarEl.offsetHeight : 0;
        const targetPosition = target.getBoundingClientRect().top + window.scrollY - navbarHeight;
        window.scrollTo({
          top: targetPosition,
          behavior: 'smooth'
        });
      }
    }
  });
});

// ── WhatsApp float: hide when footer visible ──
const whatsappFloat = document.getElementById('whatsappFloat');
const footer = document.querySelector('.footer');
if (footer && whatsappFloat) {
  const footerObserver = new IntersectionObserver(([entry]) => {
    whatsappFloat.style.opacity       = entry.isIntersecting ? '0' : '1';
    whatsappFloat.style.pointerEvents = entry.isIntersecting ? 'none' : 'auto';
  }, { threshold: 0.1 });
  footerObserver.observe(footer);
}

// ── Drag-to-scroll for Desktop on the Brand Slider ──
let isDown   = false;
let startX;
let scrollLeft;

if (modalBrandSlider) {
  modalBrandSlider.addEventListener('mousedown', (e) => {
    isDown = true;
    modalBrandSlider.classList.add('active');
    modalBrandSlider.style.scrollSnapType  = 'none';
    modalBrandSlider.style.scrollBehavior  = 'auto';
    startX     = e.pageX - modalBrandSlider.offsetLeft;
    scrollLeft = modalBrandSlider.scrollLeft;
  });

  const stopDragging = () => {
    if (!isDown) return;
    isDown = false;
    modalBrandSlider.classList.remove('active');
    modalBrandSlider.style.scrollSnapType = 'x mandatory';
    modalBrandSlider.style.scrollBehavior = 'smooth';
  };

  modalBrandSlider.addEventListener('mouseleave', stopDragging);
  modalBrandSlider.addEventListener('mouseup', stopDragging);

  modalBrandSlider.addEventListener('mousemove', (e) => {
    if (!isDown) return;
    e.preventDefault();
    const x    = e.pageX - modalBrandSlider.offsetLeft;
    const walk = (x - startX) * 2;
    modalBrandSlider.scrollLeft = scrollLeft - walk;
  });
}
