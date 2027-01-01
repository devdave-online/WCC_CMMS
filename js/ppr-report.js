/**
 * PPR shift report - the behaviour of the generated report pages (theme, back-to-top, hour selection).
 *
 * The reports are static .html files in ppr-exports/, served by URL. They used to carry this as an
 * inline <script>; a static file cannot hold a per-request nonce, so under the strict policy the script
 * lives here and ppr-exports/.htaccess allows script only from this server (release check B3).
 */
(function(){
  var KEY="ppr_report_theme";
  var html=document.documentElement;
  function apply(t){
    html.classList.toggle("theme-dark", t==="dark");
    html.classList.toggle("theme-light", t!=="dark");
    var b=document.getElementById("btn-theme");
    if(b) b.textContent = t==="dark" ? "☀ Light" : "☾ Dark";
  }
  apply("light");
  try{ localStorage.setItem(KEY,"light"); }catch(e){}
  document.getElementById("btn-theme").addEventListener("click", function(){
    var next=html.classList.contains("theme-dark")?"light":"dark";
    try{ localStorage.setItem(KEY,next); }catch(e){}
    apply(next);
  });
  var mode="all";
  var proj="";
  function run(){
    var q=(document.getElementById("f-q").value||"").toLowerCase();
    var line=document.getElementById("f-line").value;
    document.querySelectorAll("[data-row]").forEach(function(el){
      var ok=true;
      if(line && el.getAttribute("data-line")!==line) ok=false;
      var blob=(el.getAttribute("data-search")||"").toLowerCase();
      if(q && blob.indexOf(q)<0) ok=false;
      if(mode==="bf" && el.getAttribute("data-bf")!=="1") ok=false;
      if(mode==="behind" && el.getAttribute("data-band")!=="behind") ok=false;
      if(mode==="miss" && el.getAttribute("data-hit")!=="miss") ok=false;
      if(mode==="scrap" && el.getAttribute("data-scrap")!=="1") ok=false;
      if(proj){
        var ids=(el.getAttribute("data-project")||"").split(/\s+/);
        if(ids.indexOf(proj)<0) ok=false;
      }
      el.hidden=!ok;
    });
    document.querySelectorAll(".proj-acc").forEach(function(acc){
      var kids=acc.querySelectorAll(".proj-acc-body [data-row]");
      if(!kids.length) return;
      var any=false;
      kids.forEach(function(k){ if(!k.hidden) any=true; });
      acc.hidden=!any;
    });
  }
  document.getElementById("f-q").addEventListener("input", run);
  document.getElementById("f-line").addEventListener("change", run);
  document.querySelectorAll(".f-chip").forEach(function(ch){
    ch.addEventListener("click", function(){
      document.querySelectorAll(".f-chip").forEach(function(x){ x.classList.remove("is-on"); });
      ch.classList.add("is-on");
      mode=ch.getAttribute("data-f")||"all";
      run();
    });
  });
  document.querySelectorAll(".p-chip.is-in").forEach(function(ch){
    ch.addEventListener("click", function(){
      document.querySelectorAll(".p-chip.is-in").forEach(function(x){ x.classList.remove("is-on"); });
      ch.classList.add("is-on");
      proj=ch.getAttribute("data-p")||"";
      run();
    });
  });
  function openJump(){
    var id=(location.hash||"").replace(/^#/, "");
    if(!id) return;
    var el=document.getElementById(id);
    if(!el) return;
    if(el.tagName==="DETAILS") el.open=true;
    var par=el.closest && el.closest("details");
    if(par) par.open=true;
    el.classList.add("is-jump");
    setTimeout(function(){ el.classList.remove("is-jump"); }, 1600);
    try{ el.scrollIntoView({behavior:"smooth", block:"start"}); }catch(e){}
  }
  document.querySelectorAll("a.ov-line-row, a.jump-line, a.hour-jump").forEach(function(a){
    a.addEventListener("click", function(){ setTimeout(openJump, 0); });
  });
  document.querySelectorAll("tr.js-jump-line").forEach(function(tr){
    tr.addEventListener("click", function(e){
      if(e.target && e.target.closest && e.target.closest("a")) return;
      var id=tr.getAttribute("data-jump");
      if(!id) return;
      location.hash=id;
      setTimeout(openJump, 0);
    });
  });
  function selectHour(slot){
    if(!slot) return;
    var card=slot.closest(".hour-card");
    if(!card) return;
    card.querySelectorAll(".hour-slot").forEach(function(x){ x.classList.remove("is-on"); });
    slot.classList.add("is-on");
    var foot=card.querySelector(".hour-section-foot");
    if(!foot) return;
    var metrics=foot.querySelector(".hsf-metrics");
    var tot=slot.querySelector(".hour-tot .candies");
    if(metrics) metrics.innerHTML = tot ? tot.outerHTML : "";
    var noteBox=foot.querySelector(".hour-note-foot");
    var note=slot.getAttribute("data-note")||"";
    var label=slot.getAttribute("data-label")||"";
    var flag=slot.getAttribute("data-flag")||"none";
    if(noteBox){
      noteBox.className="hour-note-foot flag-"+flag+(note?"":" is-empty");
      var lab=noteBox.querySelector(".hn-lab");
      var p=noteBox.querySelector("p");
      if(lab) lab.textContent="Hour note · "+label+(flag!=="none"?" · "+flag:"");
      if(p) p.textContent=note||"No note this hour.";
    }
  }
  document.querySelectorAll(".hour-slot").forEach(function(tr){
    tr.addEventListener("click", function(e){
      if(e.target.closest && e.target.closest("a.hour-jump")) e.preventDefault();
      selectHour(tr);
    });
  });
  document.querySelectorAll("details.hour-card").forEach(function(card){
    card.addEventListener("toggle", function(){
      if(!card.open) return;
      document.querySelectorAll("details.hour-card").forEach(function(d){
        if(d!==card) d.open=false;
      });
      var on=card.querySelector(".hour-slot.is-on")||card.querySelector(".hour-slot");
      if(on) selectHour(on);
    });
  });
  run();
  openJump();
  var topBtn=document.getElementById("btn-top");
  function syncTop(){
    if(!topBtn) return;
    topBtn.classList.toggle("is-on", (window.scrollY||document.documentElement.scrollTop||0) > 240);
  }
  window.addEventListener("scroll", syncTop, {passive:true});
  syncTop();
  if(topBtn){
    topBtn.addEventListener("click", function(){
      try{ window.scrollTo({top:0, behavior:"smooth"}); }catch(e){ window.scrollTo(0,0); }
      var t=document.getElementById("top");
      if(t && t.focus) try{ t.focus(); }catch(e){}
    });
  }
})();
