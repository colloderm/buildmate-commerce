<?php
/**
 * 부품 아이콘 묶음 (2단계 Task 2). layout_header.php가 <body> 바로 아래에 한 번 넣는다.
 *
 * 쓰는 법: <svg aria-hidden="true"><use href="#i-gpu"/></svg>  (id = "i-" + 카테고리 slug)
 * 왜 SVG 묶음인가: 상품 사진이 없을 때 보여 주는 플레이스홀더다. 저작권 문제 없는 직접 그린 선 그림이고,
 * stroke="currentColor"라 CSS 글자색(코발트)을 그대로 따라간다. 색을 바꿔도 아이콘 파일을 고칠 필요가 없다.
 */
?>
<svg width="0" height="0" style="position:absolute" aria-hidden="true" focusable="false">
    <symbol id="i-cpu" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="16" y="16" width="32" height="32" rx="2"/><rect x="24" y="24" width="16" height="16"/><path d="M22 10v6M32 10v6M42 10v6M22 48v6M32 48v6M42 48v6M10 22h6M10 32h6M10 42h6M48 22h6M48 32h6M48 42h6"/></symbol>
    <symbol id="i-mainboard" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="10" y="8" width="44" height="48" rx="2"/><rect x="18" y="14" width="14" height="14"/><path d="M38 14v20M44 14v20M18 38h28M18 44h28"/><circle cx="46" cy="50" r="2"/></symbol>
    <symbol id="i-memory" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M6 22h52v16H34l-2 3-2-3H6z"/><rect x="11" y="26" width="8" height="7"/><rect x="23" y="26" width="8" height="7"/><rect x="35" y="26" width="8" height="7"/><rect x="47" y="26" width="6" height="7"/><path d="M10 44v4M16 44v4M22 44v4M42 44v4M48 44v4M54 44v4"/></symbol>
    <symbol id="i-gpu" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="6" y="18" width="52" height="26" rx="3"/><circle cx="22" cy="31" r="8"/><circle cx="42" cy="31" r="8"/><path d="M12 44v6h24v-6"/></symbol>
    <symbol id="i-storage" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="6" y="25" width="52" height="14" rx="1"/><rect x="14" y="28" width="12" height="8"/><rect x="30" y="28" width="12" height="8"/><circle cx="52" cy="32" r="2"/><path d="M6 29v6"/></symbol>
    <symbol id="i-psu" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="10" y="14" width="44" height="36" rx="2"/><circle cx="30" cy="32" r="11"/><path d="M30 21v22M19 32h22M22.5 24.5l15 15M37.5 24.5l-15 15"/><path d="M46 22v6"/></symbol>
    <symbol id="i-case" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="18" y="6" width="28" height="52" rx="2"/><circle cx="32" cy="14" r="2.5"/><path d="M24 24h16M24 30h16M24 36h16"/><path d="M22 58v2M42 58v2"/></symbol>
    <!-- 주변장치(9단계 Task 1): 키보드 + 줄 달린 마우스 -->
    <symbol id="i-peripheral" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="4" y="30" width="38" height="20" rx="2"/><path d="M10 37h4M18 37h4M26 37h4M34 37h2M10 43h22"/><rect x="47" y="26" width="13" height="22" rx="6.5"/><path d="M53.5 26v7M53.5 26c0-6 4-8 6-12"/></symbol>
    <!-- 찜하기 하트(12단계 Task 2). fill을 적지 않는다: 찜한 상품은 CSS가 채운다 -->
    <symbol id="i-heart" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path d="M12 20.5S3.5 15.4 3.5 9.3A4.6 4.6 0 0 1 12 6.8a4.6 4.6 0 0 1 8.5 2.5c0 6.1-8.5 11.2-8.5 11.2z"/></symbol>
    <symbol id="i-logo" viewBox="0 0 32 32" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="6" y="6" width="20" height="20" rx="2"/><path d="M11 2v4M16 2v4M21 2v4M11 26v4M16 26v4M21 26v4M2 11h4M2 16h4M2 21h4M26 11h4M26 16h4M26 21h4"/><path d="M12 16h8M16 12v8"/></symbol>
</svg>
