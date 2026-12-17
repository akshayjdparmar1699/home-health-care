import { useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { Check, ChevronDown, Search } from 'lucide-react';

/**
 * A dropdown with a search box, for long lists such as staff or clients.
 *
 * options: [{ value, label, sub? }]; `sub` (designation, city...) is shown small and is searchable.
 * emptyLabel: text of the "nothing chosen" choice (e.g. "All staff"); leave it out to hide that choice.
 * onChange receives the chosen value as a string ('' for the empty choice).
 */
export default function SearchSelect({ value, onChange, options, placeholder = 'Select', emptyLabel, disabled = false, required = false, className = '', loading = false }) {
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [active, setActive] = useState(0);
    const [pos, setPos] = useState(null);
    const buttonRef = useRef(null);
    const panelRef = useRef(null);
    const searchRef = useRef(null);
    const listRef = useRef(null);

    const selected = options.find((o) => String(o.value) === String(value ?? ''));

    const choices = useMemo(() => {
        const q = query.trim().toLowerCase();
        const matches = q ? options.filter((o) => `${o.label} ${o.sub || ''}`.toLowerCase().includes(q)) : options;
        return emptyLabel && !q ? [{ value: '', label: emptyLabel, empty: true }, ...matches] : matches;
    }, [options, query, emptyLabel]);

    // The list is drawn on <body> (so a modal cannot clip it) and placed under the button, or above it near the bottom of the screen.
    const place = () => {
        const r = buttonRef.current?.getBoundingClientRect();
        if (!r) return;
        const height = 320;
        const below = window.innerHeight - r.bottom;
        const up = below < height && r.top > below;
        setPos({ left: r.left, width: Math.max(r.width, 240), top: up ? undefined : r.bottom + 4, bottom: up ? window.innerHeight - r.top + 4 : undefined });
    };

    useLayoutEffect(() => {
        if (!open) return;
        place();
        const onMove = (e) => {
            if (panelRef.current?.contains(e.target)) return;
            place();
        };
        window.addEventListener('resize', onMove);
        window.addEventListener('scroll', onMove, true);
        return () => {
            window.removeEventListener('resize', onMove);
            window.removeEventListener('scroll', onMove, true);
        };
    }, [open]);

    useEffect(() => {
        if (!open) return;
        const onDown = (e) => {
            if (!panelRef.current?.contains(e.target) && !buttonRef.current?.contains(e.target)) setOpen(false);
        };
        document.addEventListener('mousedown', onDown);
        document.addEventListener('touchstart', onDown);
        searchRef.current?.focus();
        return () => {
            document.removeEventListener('mousedown', onDown);
            document.removeEventListener('touchstart', onDown);
        };
    }, [open]);

    useEffect(() => setActive(0), [query]);

    useEffect(() => {
        listRef.current?.children[active]?.scrollIntoView({ block: 'nearest' });
    }, [active]);

    const show = () => {
        if (disabled) return;
        setQuery('');
        const i = choices.findIndex((o) => String(o.value) === String(value ?? ''));
        setActive(i > 0 ? i : 0);
        setOpen(true);
    };

    const choose = (option) => {
        onChange(String(option.value));
        setOpen(false);
        buttonRef.current?.focus();
    };

    const onKey = (e) => {
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            setActive((i) => Math.min(i + 1, choices.length - 1));
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            setActive((i) => Math.max(i - 1, 0));
        } else if (e.key === 'Enter') {
            e.preventDefault();
            if (choices[active]) choose(choices[active]);
        } else if (e.key === 'Escape') {
            // Close only this list, not the modal around it.
            e.preventDefault();
            e.stopPropagation();
            e.nativeEvent.stopImmediatePropagation();
            setOpen(false);
            buttonRef.current?.focus();
        } else if (e.key === 'Tab') {
            setOpen(false);
        }
    };

    return (
        <div className={`relative ${className}`}>
            <button
                ref={buttonRef}
                type="button"
                className={`input flex w-full items-center gap-2 text-left ${disabled ? 'cursor-not-allowed opacity-60' : ''}`}
                onClick={() => (open ? setOpen(false) : show())}
                onKeyDown={(e) => {
                    if (!open && (e.key === 'ArrowDown' || e.key === 'Enter' || e.key === ' ')) {
                        e.preventDefault();
                        show();
                    }
                }}
                disabled={disabled}
                aria-haspopup="listbox"
                aria-expanded={open}
            >
                <span className={`min-w-0 flex-1 truncate ${selected ? 'text-slate-800' : 'text-slate-400'}`}>
                    {selected ? (
                        <>
                            {selected.label}
                            {selected.sub && <span className="text-slate-400"> · {selected.sub}</span>}
                        </>
                    ) : loading ? (
                        'Loading...'
                    ) : (
                        emptyLabel || placeholder
                    )}
                </span>
                <ChevronDown size={16} className={`shrink-0 text-slate-400 transition ${open ? 'rotate-180' : ''}`} />
            </button>

            {/* Lets the browser's "please fill in" check work like on a normal <select>. */}
            {required && (
                <input
                    tabIndex={-1}
                    aria-hidden="true"
                    className="pointer-events-none absolute inset-x-0 bottom-0 h-px w-full opacity-0"
                    value={value ?? ''}
                    onChange={() => {}}
                    onFocus={() => buttonRef.current?.focus()}
                    required
                />
            )}

            {open &&
                pos &&
                createPortal(
                    <div
                        ref={panelRef}
                        className="fixed z-[90] overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-xl"
                        style={{ left: pos.left, width: pos.width, top: pos.top, bottom: pos.bottom }}
                        onKeyDown={onKey}
                    >
                        <div className="flex items-center gap-2 border-b border-slate-100 px-3 py-2">
                            <Search size={15} className="shrink-0 text-slate-400" />
                            <input
                                ref={searchRef}
                                className="w-full border-0 bg-transparent p-0 text-sm outline-none focus:ring-0"
                                placeholder="Type to search..."
                                value={query}
                                onChange={(e) => setQuery(e.target.value)}
                            />
                        </div>
                        <ul ref={listRef} role="listbox" className="max-h-64 overflow-y-auto py-1">
                            {choices.length === 0 ? (
                                <li className="px-3 py-3 text-center text-sm text-slate-400">No match for "{query}"</li>
                            ) : (
                                choices.map((o, i) => {
                                    const isSelected = String(o.value) === String(value ?? '');
                                    return (
                                        <li
                                            key={`${o.value}-${i}`}
                                            role="option"
                                            aria-selected={isSelected}
                                            className={`flex cursor-pointer items-center gap-2 px-3 py-2 text-sm ${i === active ? 'bg-brand-50' : ''} ${o.empty ? 'text-slate-500' : 'text-slate-800'}`}
                                            onMouseEnter={() => setActive(i)}
                                            onMouseDown={(e) => e.preventDefault()}
                                            onClick={() => choose(o)}
                                        >
                                            <span className="min-w-0 flex-1 truncate">
                                                {o.label}
                                                {o.sub && <span className="text-xs text-slate-400"> · {o.sub}</span>}
                                            </span>
                                            {isSelected && <Check size={15} className="shrink-0 text-brand-600" />}
                                        </li>
                                    );
                                })
                            )}
                        </ul>
                    </div>,
                    document.body,
                )}
        </div>
    );
}

/** Staff list → options ("Name · Designation"). */
export const staffOptions = (staff) => (staff || []).map((s) => ({ value: s.id, label: s.name, sub: s.designation || '' }));

/** Client list → options ("Name · City"). */
export const clientOptions = (clients) => (clients || []).map((c) => ({ value: c.id, label: c.name, sub: c.city || '' }));
