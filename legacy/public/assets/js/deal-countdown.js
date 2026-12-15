/*
 * 특가 남은 시간 카운트다운 (3단계 Task 6). 레거시 공통 머리글이 모든 화면에 불러온다.
 *
 * - 서버가 그린 남은 초(data-deal-remaining)에서 1초씩 뺀다. 고객 PC 시계를 쓰지 않으므로 시계가 틀려도 서버 기준으로 끝난다
 * - 0이 되면: 메인의 특가 카드(data-deal-card)는 지우고, 카드가 하나도 안 남으면 특가 구역째 지운다.
 *   그 밖의 화면(목록·상세·장바구니)은 새로고침해서 서버가 정가로 다시 그리게 한다 (합계·담기 한도까지 서버 규칙 그대로)
 * - 가격·한도의 진짜 판단은 서버(SpecialDeals)가 한다. 이 스크립트는 보여 주기만 한다
 */
(() => {
    const clocks = [...document.querySelectorAll('[data-deal-remaining]')];
    if (clocks.length === 0) {
        return;
    }

    const startedAt = performance.now();
    const pad = (n) => String(n).padStart(2, '0');
    // PHP ShopFormat::dealRemainingText()와 같은 모양: "6일 23:59:12", 하루 미만이면 "23:59:12"
    const format = (s) => {
        const clock = `${pad(Math.floor((s % 86400) / 3600))}:${pad(Math.floor((s % 3600) / 60))}:${pad(s % 60)}`;
        return s >= 86400 ? `${Math.floor(s / 86400)}일 ${clock}` : clock;
    };

    const tick = () => {
        const elapsed = Math.floor((performance.now() - startedAt) / 1000);
        let reload = false;

        for (const clock of clocks) {
            if (!clock.isConnected) {
                continue;   // 이미 지운 카드
            }
            const initial = Number(clock.dataset.dealRemaining);
            const left = initial - elapsed;
            if (left > 0) {
                clock.textContent = format(left);
                continue;
            }

            const card = clock.closest('[data-deal-card]');
            if (card) {
                const section = card.closest('[data-deal-section]');
                card.remove();
                if (section && !section.querySelector('[data-deal-card]')) {
                    section.remove();
                }
            } else if (initial > 0) {
                reload = true;   // 처음부터 0 이하였다면(서버와 같은 초에 끝남) 새로고침을 되풀이하지 않는다
            }
        }

        if (reload) {
            window.location.reload();
            return;
        }
        // 다음 초 경계에 맞춰 다시 (setInterval은 탭이 쉬는 동안 밀린다)
        setTimeout(tick, 1000 - ((performance.now() - startedAt) % 1000));
    };

    tick();
})();
