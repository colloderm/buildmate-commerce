/*
 * 관리자 대시보드 차트 (6단계 Task 4). Views/admin/home.php만 읽는다.
 *
 * 서버가 그린 표 위에 SVG 차트를 더한다: [data-chart] 칸마다 /admin/api/stats/{이름}?{data-query}를 불러 그린다.
 * - sales: 매출 세로 막대. 금색 접점 줄(쇼핑몰 슬롯과 같은 모양)에 꽂힌 막대. 마우스·터치·← → 키로 값을 본다.
 *   월별이면 막대를 눌러(또는 Enter) 그 달을 하루씩 보는 화면으로 간다 (표의 날짜 링크와 같은 주소)
 * - funnel: 단계별 방문자 가로 막대. 값이 막대 옆에 다 적혀 있어 따로 올려 볼 것이 없다
 * 라이브러리를 쓰지 않는다(계획서 결정). 이 파일이 없거나 API가 실패하면 표가 펼쳐진 채 남으므로 숫자를 잃지 않는다.
 */
(() => {
    'use strict';

    const SVG = 'http://www.w3.org/2000/svg';
    const STEPS = { product_view: '상품 조회', cart_add: '장바구니 담기', checkout_enter: '주문서 열기', payment_approved: '결제 완료' };

    /** SVG 요소 하나. 글자는 textContent로만 넣는다 */
    const el = (name, attrs, text) => {
        const node = document.createElementNS(SVG, name);
        Object.entries(attrs).forEach(([key, value]) => node.setAttribute(key, value));
        if (text !== undefined) node.textContent = text;
        return node;
    };

    /** 축 숫자: 길어지지 않게 큰 단위 하나로 (1.5억, 2,000만) */
    const short = (n) => {
        if (n >= 1e8) return (n / 1e8).toLocaleString('ko-KR', { maximumFractionDigits: 2 }) + '억';
        if (n >= 1e4) return (n / 1e4).toLocaleString('ko-KR', { maximumFractionDigits: 2 }) + '만';
        return n.toLocaleString('ko-KR');
    };

    /** 눈금 간격: 1·2·5 × 10ⁿ 중 5칸 안에 최댓값이 들어가는 가장 작은 것 */
    const tickStep = (max) => {
        const power = 10 ** Math.floor(Math.log10(max / 5));
        return [1, 2, 5, 10].map((m) => m * power).find((step) => step * 5 >= max);
    };

    function drawSales(box, { sales, period }) {
        const series = sales.series;
        const width = box.clientWidth;
        const height = 260;
        const pad = { top: 12, right: 8, bottom: 38, left: 60 };
        const plot = { w: width - pad.left - pad.right, h: height - pad.top - pad.bottom };
        const base = pad.top + plot.h;
        const max = Math.max(5, ...series.map((row) => row.revenue));
        const step = tickStep(max);
        const ticks = Math.ceil(max / step);   // 쓰는 칸만 그려 위가 비지 않게
        const y = (value) => base - (value / (step * ticks)) * plot.h;
        const band = plot.w / series.length;
        // 막대 사이 2px 틈, 최대 24px. 2년을 일 단위로 보면(731개) 틈 없이 붙인다
        const bar = band >= 4 ? Math.min(24, band - 2) : band;

        const monthly = period.unit === 'month';
        const svg = el('svg', {
            width, height, viewBox: `0 0 ${width} ${height}`, tabindex: 0, role: 'group',
            'aria-label': `기간 매출 막대 차트, ${series.length}개. 왼쪽·오른쪽 화살표로 하나씩 읽습니다.${monthly ? ' Enter를 누르면 그 달을 하루씩 봅니다.' : ''} 같은 숫자가 아래 표에 있습니다.`,
        });
        for (let i = 0; i <= ticks; i++) {
            svg.append(el('line', { class: 'gridline', x1: pad.left, x2: width - pad.right, y1: y(step * i), y2: y(step * i) }));
            svg.append(el('text', { class: 'tick', x: pad.left - 8, y: y(step * i) + 4, 'text-anchor': 'end' }, short(step * i)));
        }

        // 마우스를 올린 칸의 바탕 (막대가 낮거나 0이어도 어디를 보고 있는지 보이게)
        const cursor = el('rect', { class: 'cursor', y: pad.top, width: Math.max(band, 2), height: plot.h, visibility: 'hidden' });
        svg.append(cursor);

        const bars = series.map((row, i) => {
            const x = pad.left + band * i + (band - bar) / 2;
            const top = y(row.revenue);
            const r = bar >= 8 ? Math.min(4, base - top) : 0;
            // 위만 둥글고 아래는 접점 줄에 꽂히게 각지게
            const path = el('path', { class: 'bar', d: `M${x} ${base}V${top + r}q0 ${-r} ${r} ${-r}h${bar - 2 * r}q${r} 0 ${r} ${r}V${base}z` });
            svg.append(path);
            return path;
        });
        // 오늘이 든 마지막 묶음은 아직 끝나지 않았다: 옅게 그려 "매출이 떨어졌다"로 읽히지 않게
        const unfinished = period.to === box.dataset.today;
        if (unfinished) bars[bars.length - 1].classList.add('is-unfinished');

        svg.append(el('line', { class: 'contacts', x1: pad.left, x2: width - pad.right, y1: base + 4, y2: base + 4 }));

        // 월별은 말일까지 합친 값이라 말일로 적는다(표와 같음). 덜 끝난 마지막 달은 기간의 끝 날짜
        const monthEnd = (date) => {
            const end = new Date(Date.UTC(+date.slice(0, 4), +date.slice(5, 7), 0)).toISOString().slice(0, 10);
            return end < period.to ? end : period.to;
        };
        const monthStart = (date) => (date > period.from ? date : period.from);   // 잘린 첫 달은 기간의 시작일부터
        // 월별이거나 1년이 넘으면 연도까지 (25/12/31): 같은 월/일이 두 번 나올 수 있다
        const long = monthly || new Date(period.to) - new Date(period.from) > 366 * 864e5;
        const label = (date) => (monthly ? monthEnd(date) : date).slice(long ? 2 : 5).replaceAll('-', '/');
        const every = Math.ceil(series.length / Math.max(1, Math.floor(plot.w / 64)));
        series.forEach((row, i) => {
            if (i % every === 0) svg.append(el('text', { class: 'tick', x: pad.left + band * (i + 0.5), y: base + 26, 'text-anchor': 'middle' }, label(row.date)));
        });

        const tip = document.createElement('p');
        tip.className = 'chart-tip';
        tip.setAttribute('aria-live', 'polite');
        tip.hidden = true;
        let active = -1;
        const show = (i) => {
            if (i === active) return;
            active = i;
            const row = series[i];
            const when = { day: row.date, week: `${row.date} 시작 주`, month: `${monthStart(row.date)} ~ ${monthEnd(row.date)}` }[period.unit];
            const strong = document.createElement('strong');
            strong.textContent = `${row.revenue.toLocaleString('ko-KR')}원`;
            tip.replaceChildren(strong, ` ${row.orders.toLocaleString('ko-KR')}건`, document.createElement('br'),
                when + (unfinished && i === series.length - 1 ? ' (오늘 지금까지)' : ''));
            tip.hidden = false;
            cursor.setAttribute('x', pad.left + band * i);
            cursor.setAttribute('visibility', 'visible');
            const center = pad.left + band * (i + 0.5);
            tip.style.left = `${Math.min(Math.max(0, center - tip.offsetWidth / 2), width - tip.offsetWidth)}px`;
        };
        const hide = () => {
            active = -1;
            tip.hidden = true;
            cursor.setAttribute('visibility', 'hidden');
        };
        const clamp = (i) => Math.min(series.length - 1, Math.max(0, i));
        const indexAt = (event) => Math.floor((event.clientX - svg.getBoundingClientRect().left - pad.left) / band);
        const point = (event) => show(clamp(indexAt(event)));
        svg.addEventListener('pointermove', point);
        svg.addEventListener('pointerdown', point);
        svg.addEventListener('pointerleave', hide);
        svg.addEventListener('blur', hide);
        if (monthly) {
            const open = (i) => {
                if (!series[i]) return;   // 막대 밖(축 숫자 자리)을 누름
                const { date } = series[i];
                location.assign(`/admin?${new URLSearchParams({ from: monthStart(date), to: monthEnd(date), unit: 'day' })}`);
            };
            svg.classList.add('is-clickable');
            svg.addEventListener('click', (event) => open(indexAt(event)));   // 막대가 낮거나 0이어도 그 달의 세로 칸 전체가 눌린다
            svg.addEventListener('keydown', (event) => {
                if (event.key === 'Enter') open(active);
            });
        }
        svg.addEventListener('keydown', (event) => {
            const move = { ArrowLeft: -1, ArrowRight: 1 }[event.key];
            if (move === undefined) return;
            event.preventDefault();
            show(active < 0 ? (move > 0 ? 0 : series.length - 1) : clamp(active + move));
        });

        box.replaceChildren(svg, tip);
        const notes = [
            monthly && '막대를 누르면 그 달을 하루씩 볼 수 있습니다.',
            unfinished && '옅은 막대는 오늘이 들어 있어 아직 끝나지 않은 기간입니다.',
        ].filter(Boolean);
        if (notes.length > 0) {
            const note = document.createElement('p');
            note.className = 'panel-note';
            note.textContent = notes.join(' ');
            box.append(note);
        }
    }

    function drawFunnel(box, { funnel }) {
        const width = box.clientWidth;
        const row = 34;
        const left = 104;
        const steps = funnel.steps;
        const max = Math.max(1, ...steps.map((step) => step.visitors));
        const room = width - left - 92;   // 오른쪽 92px은 막대 끝의 숫자 자리
        const svg = el('svg', {
            width, height: row * steps.length, viewBox: `0 0 ${width} ${row * steps.length}`, role: 'img',
            'aria-label': steps.map((step) => `${STEPS[step.type]} ${step.visitors.toLocaleString('ko-KR')}명`).join(', '),
        });
        steps.forEach((step, i) => {
            const w = (step.visitors / max) * room;
            const r = Math.min(4, w);
            const top = i * row + 7;
            svg.append(el('text', { class: 'name', x: 0, y: top + 15 }, STEPS[step.type]));
            svg.append(el('path', { class: 'bar', d: `M${left} ${top}h${w - r}q${r} 0 ${r} ${r}v${20 - 2 * r}q0 ${r} ${-r} ${r}H${left}z` }));
            svg.append(el('text', { class: 'value', x: left + w + 8, y: top + 15 }, `${step.visitors.toLocaleString('ko-KR')}명`));
        });
        box.replaceChildren(svg);
    }

    const DRAW = { sales: drawSales, funnel: drawFunnel };

    document.querySelectorAll('[data-chart]').forEach(async (box) => {
        const table = box.parentElement.querySelector('.chart-table');   // 긴 매출 표만 접는다
        box.hidden = false;   // 높이는 CSS가 미리 잡아 둔다(그려질 때 아래가 밀리지 않게)
        if (table) table.open = false;
        try {
            const response = await fetch(`/admin/api/stats/${box.dataset.chart}?${box.dataset.query}`, { headers: { Accept: 'application/json' } });
            if (!response.ok) throw new Error(`HTTP ${response.status}`);
            const data = await response.json();
            let drawn = 0;
            // 창 너비가 바뀌면 다시 그린다 (처음 한 번도 여기서). 높이만 바뀐 것은 무시
            new ResizeObserver(() => {
                if (box.clientWidth === 0 || box.clientWidth === drawn) return;
                drawn = box.clientWidth;
                DRAW[box.dataset.chart](box, data);
            }).observe(box);
        } catch (error) {
            box.classList.add('is-failed');
            box.textContent = '차트를 불러오지 못했습니다. 숫자는 아래 표에서 볼 수 있습니다.';
            if (table) table.open = true;
        }
    });
})();
