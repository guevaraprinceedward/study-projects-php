<style>

/* Lahat ng style dito ay para sa laman ng dashboard lang. Hindi ginagalaw ang sidebar. */

#mainContent {

    background:
        radial-gradient(520px 420px at 12% 18%,rgba(201,168,76,.16),transparent 70%),
        radial-gradient(560px 460px at 92% 42%,rgba(106,170,82,.09),transparent 70%),
        radial-gradient(600px 480px at 45% 95%,rgba(192,57,43,.11),transparent 70%)

}

#mainContent .topbar {

    background:rgba(11,11,9,.55);
    border-bottom-color:rgba(255,255,255,.07)

}

#mainContent .dash-body {

    width:100%;
    margin:0 auto;
    gap:20px

}

#mainContent .profile-card,
#mainContent .stat-card,
#mainContent .orders-card,
#ordersModal .om-box {

    background:linear-gradient(145deg,rgba(255,255,255,.075),rgba(255,255,255,.022));
    border:1px solid rgba(255,255,255,.1);
    border-radius:18px;
    box-shadow:0 18px 40px rgba(0,0,0,.28),inset 0 1px 0 rgba(255,255,255,.07);
    -webkit-backdrop-filter:blur(18px);
    backdrop-filter:blur(18px)

}

#mainContent .profile-card::before,
#mainContent .stat-card::before {

    background:linear-gradient(90deg,transparent,rgba(201,168,76,.6),transparent);
    height:1px

}

#mainContent .stat-card {

    padding:22px;
    transition:border-color .2s,transform .2s

}

#mainContent .stat-card:hover {

    border-color:rgba(201,168,76,.4);
    transform:translateY(-2px)

}

#mainContent .stat-label {

    text-transform:none;
    letter-spacing:0;
    font-size:13px;
    color:#a6a390

}

#mainContent .stat-sub,
#mainContent .profile-meta {

    color:#94917e

}

#mainContent .stat-value {

    font-size:clamp(24px,2.4vw,36px)

}

#mainContent .stat-icon {

    border-radius:12px;
    margin-bottom:10px

}

.orders-card {

    display:flex;
    align-items:center;
    justify-content:space-between;
    flex-wrap:wrap;
    gap:16px;
    padding:24px 28px

}

.orders-card h2,
.om-hd h2 {

    font-family:'Cormorant Garamond',serif;
    font-size:22px;
    color:var(--cream)

}

.orders-card p {

    font-size:13px;
    color:#94917e;
    margin-top:2px

}

.om-btn {

    font-family:'Jost',sans-serif;
    font-size:13px;
    font-weight:600;
    padding:11px 20px;
    border-radius:12px;
    border:1px solid rgba(201,168,76,.45);
    background:rgba(201,168,76,.14);
    color:#e0c377;
    cursor:pointer

}

.om-btn:hover:not(:disabled) {

    background:rgba(201,168,76,.26)

}

.om-btn:disabled {

    opacity:.35;
    cursor:not-allowed

}

.om-btn:focus-visible {

    outline:2px solid var(--gold);
    outline-offset:2px

}

#ordersModal {

    position:fixed;
    inset:0;
    z-index:300;
    display:none;
    align-items:center;
    justify-content:center;
    padding:20px;
    background:rgba(0,0,0,.65);
    -webkit-backdrop-filter:blur(6px);
    backdrop-filter:blur(6px)

}

#ordersModal.show {

    display:flex

}

#ordersModal .om-box {

    width:100%;
    max-width:860px;
    max-height:calc(100dvh - 40px);
    display:flex;
    flex-direction:column;
    background-color:rgba(22,22,18,.82)

}

.om-hd,
.om-ft {

    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:10px;
    padding:18px 22px

}

.om-body {

    overflow-y:auto;
    padding:0 14px

}

#ordersModal .table-card {

    background:transparent;
    border:none

}

#ordersModal tr[hidden] {

    display:none !important

}

.om-ft span {

    font-size:12.5px;
    color:#94917e

}

</style>

<div id="ordersModal">
    <div class="om-box" role="dialog" aria-modal="true" aria-labelledby="omTitle">
        <div class="om-hd">
            <h2 id="omTitle">Recent orders</h2>
            <button type="button" class="om-btn" id="omClose">Close</button>
        </div>
        <div class="om-body" id="omBody"></div>
        <div class="om-ft">
            <button type="button" class="om-btn" id="omPrev">Previous</button>
            <span id="omInfo"></span>
            <button type="button" class="om-btn" id="omNext">Next</button>
        </div>
    </div>
</div>

<script>

(function () {

    const PER_PAGE = 7;

    const table = document.querySelector('.dash-body .table-card');

    if (!table)

        return;

    const section = table.parentElement;
    const modal = document.getElementById('ordersModal');
    const rows = [...table.querySelectorAll('tbody tr:not(.empty-row)')];
    const pending = rows.filter(r => r.querySelector('.order-status.pending')).length;
    const pages = Math.max(1, Math.ceil(rows.length / PER_PAGE));

    let page = 1;

    // Ililipat ang table sa modal at papalitan ng maliit na card sa dashboard
    document.getElementById('omBody').appendChild(table);

    section.className = 'orders-card';
    section.innerHTML = `
        <div>
            <h2>Recent orders</h2>
            <p>${rows.length} latest order${rows.length === 1 ? '' : 's'}, ${pending} pending</p>
        </div>
        <div>
            <a href="admin-analytics.php" class="section-link" style="margin-right:16px">Full analytics</a>
            <button type="button" class="om-btn" id="omOpen">View orders</button>
        </div>`;

    function render() {

        rows.forEach((r, i) => r.hidden = i < (page - 1) * PER_PAGE || i >= page * PER_PAGE);

        document.getElementById('omInfo').textContent = 'Page ' + page + ' of ' + pages;
        document.getElementById('omPrev').disabled = page === 1;
        document.getElementById('omNext').disabled = page === pages;
        document.getElementById('omBody').scrollTop = 0;

    }

    function setOpen(open) {

        modal.classList.toggle('show', open);
        document.body.style.overflow = open ? 'hidden' : '';

        document.getElementById(open ? 'omClose' : 'omOpen').focus();

    }

    document.getElementById('omOpen').addEventListener('click', () => {

        page = 1;
        render();
        setOpen(true);

    });

    document.getElementById('omClose').addEventListener('click', () => setOpen(false));
    document.getElementById('omPrev').addEventListener('click', () => { page--; render(); });
    document.getElementById('omNext').addEventListener('click', () => { page++; render(); });

    modal.addEventListener('click', e => {

        if (e.target === modal)

            setOpen(false);

    });

    document.addEventListener('keydown', e => {

        if (e.key === 'Escape' && modal.classList.contains('show'))

            setOpen(false);

    });

    render();

})();

</script>

<script>

(function () {

    // Pangatlong card = Total Customers
    const box = document.querySelector('.stat-row .stat-card:nth-child(3) .stat-value');

    if (!box)

        return;

    async function updateCustomers() {

        try {

            const r = await fetch('dashboard-live.php', {

                cache: 'no-store',
                credentials: 'same-origin'

            });

            const data = await r.json();

            box.textContent = Number(data.customers).toLocaleString('en-PH');

        } catch (e) {

            // Mananatili ang huling bilang kapag pumalya ang request

        }

    }

    updateCustomers();
    setInterval(updateCustomers, 5000);

})();

</script>