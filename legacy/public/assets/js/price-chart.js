/*
 * 상품 상세 가격 그래프의 마우스 말풍선 (8단계 Task 2).
 * 서버가 그린 SVG(.price-chart)의 data-tips = [{x1, x2, y, text}] (viewBox 단위 구간)을 읽어,
 * 마우스가 있는 날의 구간을 찾아 세로선과 "기간  가격 (특가)" 말풍선을 보여 준다.
 * JS가 없어도 같은 내용이 요약과 "날짜별 가격" 표에 있다. 움직임 효과는 넣지 않는다.
 */
(function () {
    document.querySelectorAll('.price-chart').forEach(function (svg) {
        var tips = JSON.parse(svg.getAttribute('data-tips') || '[]');
        var cross = svg.querySelector('.price-cross');
        var box = svg.parentNode.querySelector('.price-tip');
        var viewBox = svg.viewBox.baseVal;

        function hide() {
            cross.setAttribute('visibility', 'hidden');
            box.hidden = true;
        }

        svg.addEventListener('pointermove', function (event) {
            var rect = svg.getBoundingClientRect();
            var x = (event.clientX - rect.left) / rect.width * viewBox.width;   // 화면 좌표 → viewBox 좌표
            var tip = tips.find(function (t) { return x >= t.x1 && x <= t.x2; });
            if (!tip) { hide(); return; }

            cross.setAttribute('x1', x);
            cross.setAttribute('x2', x);
            cross.setAttribute('visibility', 'visible');
            box.textContent = tip.text;
            box.hidden = false;
            // 말풍선은 세로선 옆, 판 밖으로 나가지 않게 오른쪽 절반에서는 왼쪽에 붙인다
            var left = x / viewBox.width * rect.width;
            var onRight = left > rect.width / 2;
            box.style.left = onRight ? '' : (left + 10) + 'px';
            box.style.right = onRight ? (rect.width - left + 10) + 'px' : '';
            box.style.top = Math.max(0, tip.y / viewBox.height * rect.height - 36) + 'px';
        });
        svg.addEventListener('pointerleave', hide);
    });
})();
