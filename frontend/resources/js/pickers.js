// Own dropdowns and calendars for every form. The original field stays in the page and keeps the value,
// so validation, form scripts and the server work as before.
const text = window.pickerText;
const locale = document.documentElement.lang || "id";

function make(tag, props = {}, ...children) {
    const element = Object.assign(document.createElement(tag), props);
    element.append(...children);
    return element;
}

function changed(field) {
    field.dispatchEvent(new Event("input", { bubbles: true }));
    field.dispatchEvent(new Event("change", { bubbles: true }));
}

/** A panel under its trigger. The popover layer keeps it above cards that clip their content. */
function makePanel(trigger, panel, onOpen) {
    panel.popover = "manual";
    trigger.after(panel);
    const isOpen = () => panel.matches(":popover-open");

    function place() {
        const field = trigger.getBoundingClientRect();
        const below = window.innerHeight - field.bottom - 12;
        const above = field.top - 12;
        const up = below < Math.min(panel.scrollHeight, 340) && above > below;
        panel.style.minWidth = `${field.width}px`;
        panel.style.maxHeight = `${Math.max(160, up ? above : below)}px`;
        panel.style.left = `${Math.max(8, Math.min(field.left, window.innerWidth - panel.offsetWidth - 8))}px`;
        panel.style.top = up ? `${field.top - panel.offsetHeight - 4}px` : `${field.bottom + 4}px`;
    }
    const outside = (event) => {
        if (!panel.contains(event.target) && !trigger.contains(event.target)) close(false);
    };
    const moved = (event) => {
        if (!panel.contains(event.target)) place();
    };
    function open() {
        if (isOpen() || trigger.disabled) return;
        panel.showPopover();
        trigger.setAttribute("aria-expanded", "true");
        onOpen();
        place();
        document.addEventListener("pointerdown", outside);
        document.addEventListener("focusin", outside);
        window.addEventListener("scroll", moved, true);
        window.addEventListener("resize", place);
    }
    function close(refocus = true) {
        if (!isOpen()) return;
        panel.hidePopover();
        trigger.setAttribute("aria-expanded", "false");
        document.removeEventListener("pointerdown", outside);
        document.removeEventListener("focusin", outside);
        window.removeEventListener("scroll", moved, true);
        window.removeEventListener("resize", place);
        if (refocus) trigger.focus();
    }
    trigger.setAttribute("aria-expanded", "false");
    trigger.addEventListener("click", () => (isOpen() ? close() : open()));
    panel.addEventListener("keydown", (event) => {
        if (event.key === "Escape") {
            event.preventDefault();
            close();
        }
    });
    return { open, close, isOpen, place };
}

function enhanceSelect(select, number) {
    const id = `picker-${number}`;
    const label = select.labels[0];
    const value = make("span", { className: "truncate" });
    const button = make("button", { type: "button", id, className: `${select.className} picker-button` }, value);
    const list = make("ul", { id: `${id}-list`, className: "picker-list" });
    const panel = make("div", { className: "picker-panel" });
    const search = select.options.length > 8
        ? make("input", { type: "text", className: "picker-search glass-input", placeholder: text.search, autocomplete: "off" })
        : null;
    const error = make("p", { className: "picker-error", hidden: true });
    let active = -1;

    list.setAttribute("role", "listbox");
    button.setAttribute("aria-haspopup", "listbox");
    if (label) {
        label.id ||= `${id}-label`;
        label.htmlFor = id;
        value.id = `${id}-value`;
        button.setAttribute("aria-labelledby", `${label.id} ${value.id}`);
        list.setAttribute("aria-labelledby", label.id);
    }
    const typing = search ?? button;
    typing.setAttribute("role", "combobox");
    typing.setAttribute("aria-controls", list.id);
    if (search) {
        search.setAttribute("aria-label", text.search);
        search.setAttribute("aria-expanded", "true");
        panel.append(search);
    }
    panel.append(list);

    const wrap = make("div", { className: "picker-wrap" });
    select.before(wrap);
    wrap.append(select, button, error);
    select.className = "picker-native";
    select.tabIndex = -1;
    select.setAttribute("aria-hidden", "true");

    const items = () => [...list.querySelectorAll('[role="option"]')];
    function show() {
        value.textContent = select.selectedOptions[0]?.textContent.trim() ?? "";
        value.classList.toggle("picker-empty", !select.value && select.required);
        button.disabled = select.disabled;
    }
    function activate(index) {
        const all = items();
        active = all.length ? (index + all.length) % all.length : -1;
        all.forEach((item, i) => item.classList.toggle("is-active", i === active));
        if (active < 0) return typing.removeAttribute("aria-activedescendant");
        typing.setAttribute("aria-activedescendant", all[active].id);
        all[active].scrollIntoView({ block: "nearest" });
    }
    function fill() {
        const words = (search?.value ?? "").toLowerCase().split(/\s+/).filter(Boolean);
        const options = [...select.options].filter((option) => words.every((word) => option.textContent.toLowerCase().includes(word)));
        list.replaceChildren(...options.map((option) => {
            const item = make("li", { id: `${id}-${option.index}`, className: "picker-option", textContent: option.textContent.trim() });
            item.setAttribute("role", "option");
            item.setAttribute("aria-selected", String(option.selected));
            item.addEventListener("click", () => choose(option.index));
            return item;
        }));
        if (!options.length) list.append(make("li", { className: "picker-none", textContent: text.none }));
        activate(Math.max(0, options.findIndex((option) => option.selected)));
    }
    function choose(index) {
        const different = select.selectedIndex !== index;
        select.selectedIndex = index;
        panelControl.close();
        if (different) changed(select);
    }
    const panelControl = makePanel(button, panel, () => {
        if (search) search.value = "";
        fill();
        search?.focus();
    });

    search?.addEventListener("input", () => {
        fill();
        panelControl.place();
    });
    let chosenWithSpace = false;
    // Firefox clicks the button when the space bar is released, which would open the list again
    button.addEventListener("keyup", (event) => {
        if (chosenWithSpace && event.key === " ") event.preventDefault();
        chosenWithSpace = false;
    });
    let typed = "";
    let typedAt = 0;
    typing.addEventListener("keydown", (event) => {
        if (!panelControl.isOpen()) return;
        const moves = { ArrowDown: active + 1, ArrowUp: active - 1, Home: 0, End: -1 };
        if (event.key in moves && !(search && ["Home", "End"].includes(event.key))) {
            event.preventDefault();
            activate(moves[event.key]);
        } else if (event.key === "Enter" || (event.key === " " && !search)) {
            event.preventDefault();
            chosenWithSpace = event.key === " ";
            items()[active]?.click();
        } else if (event.key === "Tab" || event.key === "Escape") {
            if (event.key === "Escape") event.preventDefault();
            panelControl.close();
        } else if (!search && event.key.length === 1) {
            typed = event.timeStamp - typedAt > 700 ? event.key : typed + event.key;
            typedAt = event.timeStamp;
            const hit = items().findIndex((item) => item.textContent.toLowerCase().startsWith(typed.toLowerCase()));
            if (hit >= 0) activate(hit);
        }
    });
    button.addEventListener("keydown", (event) => {
        if (panelControl.isOpen() || !["ArrowDown", "ArrowUp"].includes(event.key)) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        panelControl.open();
    }, true);

    select.addEventListener("invalid", (event) => {
        event.preventDefault();
        error.textContent = text.required;
        error.hidden = false;
        button.classList.add("picker-invalid");
        // The browser focuses the next empty field first
        if (select.form?.querySelector(":invalid") === select) setTimeout(() => button.focus());
    });
    select.addEventListener("change", () => {
        error.hidden = true;
        button.classList.remove("picker-invalid");
        show();
    });
    select.form?.addEventListener("reset", () => setTimeout(show));
    window.addEventListener("pageshow", show);
    show();
}

const pad = (number) => String(number).padStart(2, "0");
const toIso = (day) => `${day.getFullYear()}-${pad(day.getMonth() + 1)}-${pad(day.getDate())}`;
function fromIso(value) {
    const [year, month, day] = value.split("-").map(Number);
    return year && month && day ? new Date(year, month - 1, day) : null;
}
const format = (options) => (day) => new Intl.DateTimeFormat(locale, options).format(day);
const longDate = format({ day: "numeric", month: "long", year: "numeric" });
const fullDate = format({ weekday: "long", day: "numeric", month: "long", year: "numeric" });
const monthName = format({ month: "long", year: "numeric" });
const weekday = format({ weekday: "short" });

function enhanceDate(input) {
    const wrap = make("div", { className: "picker-wrap" });
    const shown = make("span", { className: "picker-date-text" });
    const panel = make("div", { className: "picker-panel picker-calendar" });
    const title = make("p", { className: "picker-title" });
    const grid = make("div", { className: "picker-grid" });
    let cursor = new Date();

    input.before(wrap);
    wrap.append(input, shown);
    // The value stays yyyy-mm-dd; the readable date is drawn on top of it
    input.type = "text";
    // Not readOnly, because browsers skip the required check on read-only fields
    input.inputMode = "none";
    input.autocomplete = "off";
    input.addEventListener("beforeinput", (event) => event.preventDefault());
    input.placeholder = text.pickDate;
    input.classList.add("picker-date");
    input.setAttribute("role", "combobox");
    input.setAttribute("aria-haspopup", "dialog");
    shown.setAttribute("aria-hidden", "true");
    panel.setAttribute("role", "dialog");
    panel.setAttribute("aria-label", text.pickDate);
    title.setAttribute("aria-live", "polite");

    const earliest = () => document.getElementById(input.dataset.after)?.value ?? "";
    function show() {
        const day = fromIso(input.value);
        shown.textContent = day ? longDate(day) : "";
        input.classList.toggle("has-value", Boolean(day));
    }
    function pick(value) {
        input.value = value;
        control.close();
        changed(input);
    }
    function step(months) {
        const day = new Date(cursor.getFullYear(), cursor.getMonth() + months, 1);
        const last = new Date(day.getFullYear(), day.getMonth() + 1, 0).getDate();
        day.setDate(Math.min(cursor.getDate(), last));
        cursor = day;
    }
    function draw(focus) {
        const first = new Date(cursor.getFullYear(), cursor.getMonth(), 1);
        const start = new Date(first);
        start.setDate(1 - ((first.getDay() + 6) % 7)); // Weeks start on Monday
        const days = Array.from({ length: 42 }, (_, i) => new Date(start.getFullYear(), start.getMonth(), start.getDate() + i));
        const min = earliest();
        title.textContent = monthName(cursor);
        grid.replaceChildren(
            ...days.slice(0, 7).map((day) => make("span", { className: "picker-weekday", textContent: weekday(day) })),
            ...days.map((day) => {
                const iso = toIso(day);
                const button = make("button", { type: "button", className: "picker-day", textContent: day.getDate(), disabled: iso < min });
                button.setAttribute("aria-label", fullDate(day));
                button.tabIndex = iso === toIso(cursor) ? 0 : -1;
                button.classList.toggle("is-other", day.getMonth() !== cursor.getMonth());
                button.classList.toggle("is-today", iso === toIso(new Date()));
                if (iso === input.value) button.setAttribute("aria-pressed", "true");
                button.addEventListener("click", () => pick(iso));
                return button;
            }),
        );
        if (focus) grid.querySelector('[tabindex="0"]')?.focus();
    }
    const nav = (sign, months, name) => {
        const button = make("button", { type: "button", className: "picker-nav", textContent: sign });
        button.setAttribute("aria-label", name);
        button.addEventListener("click", () => {
            step(months);
            draw(false);
        });
        return button;
    };
    const today = make("button", { type: "button", className: "picker-link", textContent: text.today });
    today.addEventListener("click", () => pick(toIso(new Date())));
    const clear = make("button", { type: "button", className: "picker-link", textContent: text.clear });
    clear.addEventListener("click", () => pick(""));
    panel.append(
        make("div", { className: "picker-head" }, nav("«", -12, text.prevYear), nav("‹", -1, text.prevMonth), title,
            nav("›", 1, text.nextMonth), nav("»", 12, text.nextYear)),
        grid,
        make("div", { className: "picker-foot" }, clear, today),
    );

    const control = makePanel(input, panel, () => {
        cursor = fromIso(input.value) ?? fromIso(earliest()) ?? new Date();
        today.disabled = toIso(new Date()) < earliest();
        draw(true);
    });
    input.addEventListener("keydown", (event) => {
        if (!["Enter", " ", "ArrowDown"].includes(event.key)) return;
        event.preventDefault();
        control.open();
    });
    grid.addEventListener("keydown", (event) => {
        const days = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 }[event.key];
        const months = { PageUp: -1, PageDown: 1 }[event.key];
        if (!days && !months) return;
        event.preventDefault();
        const before = cursor;
        if (days) cursor = new Date(cursor.getFullYear(), cursor.getMonth(), cursor.getDate() + days);
        else step(event.shiftKey ? months * 12 : months);
        if (toIso(cursor) < earliest()) cursor = before;
        draw(true);
    });
    // Form scripts may also empty a date when another field changes
    document.addEventListener("change", () => setTimeout(show));
    // An end date before the new start date is no longer possible
    document.getElementById(input.dataset.after)?.addEventListener("change", () => {
        if (!input.value || input.value >= earliest()) return;
        input.value = "";
        changed(input);
    });
    input.form?.addEventListener("reset", () => setTimeout(show));
    window.addEventListener("pageshow", show);
    show();
}

// Older browsers keep their own controls
if (text && "showPopover" in HTMLElement.prototype) {
    document.querySelectorAll("select").forEach(enhanceSelect);
    document.querySelectorAll('input[type="date"]').forEach(enhanceDate);
}
