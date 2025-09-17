(function(){
  const $ = (sel, ctx=document)=>ctx.querySelector(sel);
  const $$ = (sel, ctx=document)=>Array.from(ctx.querySelectorAll(sel));

  function fmt(str, map){ return str.replace(/\{(\w+)\}/g, (_,k)=> (map[k]??'')); }

  
    function formatCOP(n, symbol){
    const s = (symbol||'$');
    const x = Math.round(n).toString().replace(/\B(?=(\d{3})+(?!\d))/g,'.');
    return s + x;
  }
  function refreshPrices(container){
    const priceEl = document.querySelector('.summary .price, .product .price');
    if(!priceEl) return;
    const raw = priceEl.textContent.trim();
    const {unit, compare, symbol} = parsePriceText(raw);
    if(!unit) return;
    const cards = Array.from(container.querySelectorAll('.bs-card'));
    cards.forEach(card=>{
      const qty = parseInt(card.getAttribute('data-qty')||'1',10);
      const main = card.querySelector('.bs-price-main');
      const cmp  = card.querySelector('.bs-price-compare');
      if (main) main.textContent = formatCOP(unit*qty, symbol);
      if (cmp){
        if (compare && compare>unit){
          cmp.style.display='block';
          cmp.textContent = formatCOP(compare*qty, symbol);
        } else {
          cmp.style.display='none';
          cmp.textContent='';
        }
      }
    });
  }

  
  function digitsInt(t){ const x = (t||'').replace(/\D/g,''); return x ? parseInt(x,10) : 0; }
  function pickSymbol(){
    const symEl = document.querySelector('.woocommerce-Price-currencySymbol');
    if (symEl && symEl.textContent.trim()) return symEl.textContent.trim();
    const price = document.querySelector('.summary .price, .product .price');
    if (!price) return '$';
    const m = price.textContent.trim().match(/[^0-9\s.]+/); // first non-digit token
    return m ? m[0].trim() : '$';
  }
  function readUnitPrices(){
    const scope = document.querySelector('.summary .price, .product .price');
    if (!scope) return {unit:0, regular:0, symbol:'$'};
    let sale=0, regular=0;
    const ins = scope.querySelector('ins'); const del = scope.querySelector('del');
    if (ins){ sale = digitsInt(ins.textContent); }
    if (del){ regular = digitsInt(del.textContent); }
    if (!sale){ // no sale, use whatever is visible
      sale = digitsInt(scope.textContent);
    }
    if (!regular){ // try to find regular via data attributes later; fallback = sale
      regular = sale;
    }
    const symbol = pickSymbol();
    return {unit:sale, regular, symbol};
  }
  function applyTierDiscount(unit, t, v){
    if (t==='percent') return Math.max(0, Math.round(unit * (1 - (v/100))));
    if (t==='fixed')   return Math.max(0, unit - v);
    return unit;
  }
  function formatCOP(n, symbol){ const s=symbol||'$'; return s + (Math.round(n)).toString().replace(/\B(?=(\d{3})+(?!\d))/g,'.'); }
  function refreshPrices(container){
    const {unit, regular, symbol} = readUnitPrices();
    if(!unit) return;
    const cards = Array.from(container.querySelectorAll('.bs-card'));
    cards.forEach(card=>{
      const qty = parseInt(card.getAttribute('data-qty')||'1',10);
      const dt  = (card.getAttribute('data-discount-type')||'none');
      const dv  = parseInt(card.getAttribute('data-discount-value')||'0',10);
      const unitAfter = applyTierDiscount(unit, dt, dv);
      const total = unitAfter * qty;
      const compare = regular * qty; // regular SEM desconto, multiplicado pela quantidade
      const main = card.querySelector('.bs-price-main');
      const cmp  = card.querySelector('.bs-price-compare');
      if (main) main.textContent = formatCOP(total, symbol);
      if (cmp){
        if (compare && compare>total){
          cmp.style.display='block';
          cmp.textContent = formatCOP(compare, symbol);
        } else {
          cmp.style.display='none';
          cmp.textContent='';
        }
      }
    });
  }

  function init(container){

    if (!container) return;
    const form = container.closest('form.cart') || document.querySelector('form.cart');
    if (!form) return;

    // Preselect: update qty and CTA once
    const active = container.querySelector('.bs-card.is-active') || container.querySelector('.bs-card');
    if (active) applyTier(active, form, true);

    container.addEventListener('click', function(e){
      const card = e.target.closest('.bs-card');
      if (!card) return;
      $$(`.bs-card`, container).forEach(c=>c.classList.remove('is-active'));
      card.classList.add('is-active');
      const input = card.querySelector('input[type="radio"]');
      if (input) input.checked = true;
      applyTier(card, form, false);
      window.dispatchEvent(new CustomEvent('bs:tierChange', {detail:{
        campaign: container.getAttribute('data-campaign')||'',
        tierIndex: parseInt(card.getAttribute('data-tier-index')||'0',10),
        qty: parseInt(card.getAttribute('data-qty')||'1',10),
      }}));
    }, {passive:true});
  }

  function applyTier(card, form, initial){
    const qty = parseInt(card.getAttribute('data-qty')||'1',10);
    if (window.BSL && +BSL.update_qty){
      const qtyInput = $('input.qty', form);
      if (qtyInput){
        qtyInput.value = String(qty);
        qtyInput.dispatchEvent(new Event('change', {bubbles:true}));
      }
    }
    if (window.BSL && +BSL.update_cta){
      const btn = form.querySelector('button[type="submit"], .single_add_to_cart_button');
      if (btn){
        btn.dataset._bsl_original = btn.dataset._bsl_original || btn.textContent;
        btn.textContent = fmt(BSL.cta_template || 'Comprar contraentrega – {qty} unid.', {qty});
      }
    }
  }

  document.addEventListener('DOMContentLoaded', function(){
    const c=document.getElementById('bsl-container'); init(c); refreshPrices(c);
  });
})();

  // Optional: observe price changes (e.g., variation switch)
  const priceNode = document.querySelector('.summary .price, .product .price');
  if (priceNode){
    const obs = new MutationObserver(()=>{
      const c=document.getElementById('bsl-container'); if(c) refreshPrices(c);
    });
    obs.observe(priceNode, {childList:true, subtree:true, characterData:true});
  }
