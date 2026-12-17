import { useEffect, useMemo, useState } from 'react';
import { CalendarPlus, Loader2, Moon, Sun } from 'lucide-react';
import api, { errorMessage } from '../lib/api';
import useFetch from '../lib/useFetch';
import { daysAgoISO, formatDate, formatTime, todayISO } from '../lib/format';
import { SHIFTS } from '../lib/staffForm';
import { Field, Modal, Spinner, Toggle, useToast } from '../components/ui';

const SHIFT_NAMES = { day: 'Day', night: 'Night' };
const DEFAULT_START = { day: '08:00', night: '20:00' };

/** Every date from `from` to `to` (inclusive) as YYYY-MM-DD. */
function datesBetween(from, to) {
    if (!from || !to || from > to) return [];
    const out = [];
    const d = new Date(from + 'T00:00:00');
    const end = new Date(to + 'T00:00:00');
    while (d <= end && out.length < 62) {
        out.push(new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10));
        d.setDate(d.getDate() + 1);
    }
    return out;
}

const emptySlot = (shift) => ({ staff_id: '', start_time: DEFAULT_START[shift] });

/**
 * Fill in duties that were done for this client but never recorded: for each date, who was there
 * for the day shift and who for the night shift. Any staff member can be chosen; one who is not
 * assigned to this client for that shift yet gets an assignment made from the rates entered here.
 */
export default function PastDutiesModal(props) {
    return props.open ? <PastDutiesForm {...props} /> : null;
}

function PastDutiesForm({ open, onClose, client, onSaved }) {
    const toast = useToast();
    const [range, setRange] = useState({ from: daysAgoISO(5), to: daysAgoISO(1) });
    const { data, loading, error } = useFetch(`/admin/clients/${client.id}/past-duties`, range);
    const [rows, setRows] = useState([]);
    const [fill, setFill] = useState({ day: '', night: '' });
    const [newSettings, setNewSettings] = useState({});
    const [notes, setNotes] = useState('');
    const [errors, setErrors] = useState({});
    const [saving, setSaving] = useState(false);

    const assignments = data?.assignments || [];
    const staff = data?.staff || [];
    const staffById = useMemo(() => Object.fromEntries(staff.map((s) => [String(s.id), s])), [staff]);
    const dutiesByDate = useMemo(() => {
        const map = {};
        (data?.duties || []).forEach((d) => (map[d.duty_date] ||= []).push(d));
        return map;
    }, [data]);

    /** This staff member's assignment with the client for a shift (active first), like the server picks it. */
    const matching = (staffId, shift) => {
        const list = assignments.filter((a) => String(a.staff_id) === String(staffId) && (a.shift_type || 'day') === shift);
        return list.find((a) => a.status === 'active') || list[0] || null;
    };

    /** Settings for a new assignment; starts from the client's latest assignment of the same shift. */
    const settingsFor = (key, shift) => {
        if (newSettings[key]) return newSettings[key];
        const like = assignments.find((a) => (a.shift_type || 'day') === shift);
        return { shift_hours: like?.shift_hours || 12, staff_rate: like?.staff_rate ?? '', client_rate: like?.client_rate ?? '', keep_active: false };
    };

    const hoursFor = (staffId, shift) => matching(staffId, shift)?.shift_hours || settingsFor(`${staffId}-${shift}`, shift).shift_hours || 12;

    const startFor = (staffId, shift) => matching(staffId, shift)?.shift_start?.slice(0, 5) || DEFAULT_START[shift];

    // One row per date whenever the range changes.
    useEffect(() => {
        setRows(datesBetween(range.from, range.to).map((date) => ({ date, day: emptySlot('day'), night: emptySlot('night') })));
        setErrors({});
    }, [range.from, range.to]);

    const setSlot = (date, shift, patch) => setRows((list) => list.map((r) => (r.date === date ? { ...r, [shift]: { ...r[shift], ...patch } } : r)));

    const chooseStaff = (date, shift, staffId) => setSlot(date, shift, { staff_id: staffId, start_time: staffId ? startFor(staffId, shift) : DEFAULT_START[shift] });

    const recordedShifts = (date) => new Set((dutiesByDate[date] || []).map((d) => d.shift_type || 'day'));

    /** Put the chosen staff on every date whose shift is still empty and not recorded yet. */
    const fillEmpty = () =>
        setRows((list) =>
            list.map((r) => {
                const done = recordedShifts(r.date);
                const next = { ...r };
                ['day', 'night'].forEach((shift) => {
                    if (fill[shift] && !r[shift].staff_id && !done.has(shift)) next[shift] = { staff_id: fill[shift], start_time: startFor(fill[shift], shift) };
                });
                return next;
            }),
        );

    const chosen = rows.flatMap((r) => ['day', 'night'].filter((shift) => r[shift].staff_id).map((shift) => ({ date: r.date, shift, ...r[shift] })));

    // Staff + shift pairs that have no assignment with this client yet.
    const newPairs = [...new Map(chosen.filter((c) => !matching(c.staff_id, c.shift)).map((c) => [`${c.staff_id}-${c.shift}`, { key: `${c.staff_id}-${c.shift}`, staff_id: c.staff_id, shift: c.shift }])).values()];

    const changeSettings = (pair, patch) => setNewSettings((all) => ({ ...all, [pair.key]: { ...settingsFor(pair.key, pair.shift), ...patch } }));

    const submit = async (e) => {
        e.preventDefault();
        setSaving(true);
        setErrors({});
        try {
            const res = await api.post(`/admin/clients/${client.id}/past-duties`, {
                duties: chosen.map((c) => ({ date: c.date, shift: c.shift, staff_id: Number(c.staff_id), start_time: c.start_time })),
                new_assignments: newPairs.map((p) => {
                    const s = settingsFor(p.key, p.shift);
                    return { staff_id: Number(p.staff_id), shift_type: p.shift, shift_hours: Number(s.shift_hours), staff_rate: s.staff_rate, client_rate: s.client_rate, keep_active: !!s.keep_active };
                }),
                notes: notes || null,
            });
            toast(`${res.data.created} ${res.data.created === 1 ? 'duty' : 'duties'} added. Approve the payment on the Attendance page.`);
            onSaved?.();
            onClose();
        } catch (err) {
            if (err.response?.status === 422) {
                // Point "duties.<i>.*" at the date + shift sent, and "new_assignments.<i>.*" at its card.
                const next = {};
                Object.entries(err.response.data.errors).forEach(([field, messages]) => {
                    const duty = field.match(/^duties\.(\d+)\./);
                    const pair = field.match(/^new_assignments\.(\d+)\.(\w+)/);
                    if (duty && chosen[Number(duty[1])]) next[`${chosen[Number(duty[1])].date}-${chosen[Number(duty[1])].shift}`] = messages[0];
                    else if (pair && newPairs[Number(pair[1])]) next[`${newPairs[Number(pair[1])].key}.${pair[2]}`] = messages[0];
                    else next[field] = messages[0];
                });
                setErrors(next);
                toast('Some entries need a fix, see the red notes.', 'error');
            } else toast(errorMessage(err), 'error');
        } finally {
            setSaving(false);
        }
    };

    const staffSelect = (value, onChange, placeholder) => (
        <select className="input min-w-0 py-2" value={value} onChange={(e) => onChange(e.target.value)}>
            <option value="">{placeholder}</option>
            {staff.map((s) => (
                <option key={s.id} value={s.id}>
                    {s.name}
                    {s.designation ? ` (${s.designation})` : ''}
                </option>
            ))}
        </select>
    );

    return (
        <Modal
            open={open}
            onClose={onClose}
            size="lg"
            title="Add past duties"
            subtitle={`Who was with ${client.name} for the day and the night on each date`}
            footer={
                <>
                    <button type="button" className="btn-secondary" onClick={onClose}>
                        Cancel
                    </button>
                    <button form="past-duties-form" className="btn-primary" disabled={saving || chosen.length === 0}>
                        {saving ? <Loader2 size={16} className="animate-spin" /> : <CalendarPlus size={16} />} Save {chosen.length || ''} {chosen.length === 1 ? 'duty' : 'duties'}
                    </button>
                </>
            }
        >
            <form id="past-duties-form" onSubmit={submit} className="space-y-4">
                <div className="grid gap-3 sm:grid-cols-2">
                    <Field label="From date" error={errors.from}>
                        <input type="date" className="input" value={range.from} max={range.to || todayISO()} onChange={(e) => setRange({ ...range, from: e.target.value })} required />
                    </Field>
                    <Field label="To date" error={errors.to}>
                        <input type="date" className="input" value={range.to} min={range.from} max={todayISO()} onChange={(e) => setRange({ ...range, to: e.target.value })} required />
                    </Field>
                </div>

                {error && <p className="rounded-xl bg-rose-50 px-3 py-2 text-sm text-rose-700">{error}</p>}

                {loading && !data ? (
                    <Spinner />
                ) : (
                    <>
                        <div className="space-y-2 rounded-2xl bg-slate-50 p-3">
                            <p className="text-xs font-semibold text-slate-500">Same staff on all empty dates</p>
                            <div className="grid gap-2 sm:grid-cols-[1fr_1fr_auto]">
                                {staffSelect(fill.day, (v) => setFill({ ...fill, day: v }), 'Day staff')}
                                {staffSelect(fill.night, (v) => setFill({ ...fill, night: v }), 'Night staff')}
                                <button type="button" className="btn-secondary" onClick={fillEmpty} disabled={!fill.day && !fill.night}>
                                    Fill dates
                                </button>
                            </div>
                        </div>

                        <ul className="divide-y divide-slate-100 rounded-2xl border border-slate-100">
                            {rows.map((row) => {
                                const recorded = dutiesByDate[row.date];
                                const done = recordedShifts(row.date);
                                return (
                                    <li key={row.date} className="space-y-2 px-3 py-3">
                                        <p className="text-sm font-semibold text-slate-800">{formatDate(row.date, { weekday: 'short', year: undefined })}</p>
                                        <div className="grid gap-2 sm:grid-cols-2">
                                            {['day', 'night'].map((shift) => {
                                                const slot = row[shift];
                                                const err = errors[`${row.date}-${shift}`];
                                                return (
                                                    <div key={shift} className="space-y-1">
                                                        <div className="flex items-center gap-2">
                                                            <span className={`flex w-16 shrink-0 items-center gap-1 text-xs font-bold ${shift === 'day' ? 'text-amber-600' : 'text-indigo-600'}`}>
                                                                {shift === 'day' ? <Sun size={13} /> : <Moon size={13} />} {SHIFT_NAMES[shift]}
                                                            </span>
                                                            <div className="min-w-0 flex-1">{staffSelect(slot.staff_id, (v) => chooseStaff(row.date, shift, v), done.has(shift) ? 'Recorded already' : 'No duty')}</div>
                                                            <input
                                                                type="time"
                                                                className="input w-28 py-2"
                                                                value={slot.start_time}
                                                                onChange={(e) => setSlot(row.date, shift, { start_time: e.target.value })}
                                                                disabled={!slot.staff_id}
                                                                title="Duty start time"
                                                                required={!!slot.staff_id}
                                                            />
                                                        </div>
                                                        {slot.staff_id && (
                                                            <p className="pl-16 text-xs text-slate-500">
                                                                {hoursFor(slot.staff_id, shift)} hrs, ends {endTime(row.date, slot.start_time, hoursFor(slot.staff_id, shift))}
                                                                {!matching(slot.staff_id, shift) && <span className="font-semibold text-amber-700"> · new assignment</span>}
                                                            </p>
                                                        )}
                                                        {err && <p className="pl-16 text-xs font-semibold text-rose-600">{err}</p>}
                                                    </div>
                                                );
                                            })}
                                        </div>
                                        {recorded && (
                                            <p className="text-xs text-emerald-700">
                                                Already recorded: {recorded.map((d) => `${SHIFT_NAMES[d.shift_type || 'day']} ${d.staff?.name} (${formatTime(d.clock_in)}${d.clock_out ? ` - ${formatTime(d.clock_out)}` : ', on duty'})`).join(', ')}
                                            </p>
                                        )}
                                    </li>
                                );
                            })}
                        </ul>

                        {newPairs.length > 0 && (
                            <div className="space-y-3">
                                <div>
                                    <p className="text-sm font-bold text-slate-900">New assignments</p>
                                    <p className="text-xs text-slate-500">These staff are not assigned to {client.name} for this shift yet. They will be assigned from these dates, and the client shows on their staff page.</p>
                                </div>
                                {newPairs.map((pair) => {
                                    const s = settingsFor(pair.key, pair.shift);
                                    return (
                                        <div key={pair.key} className="space-y-3 rounded-2xl border border-amber-200 bg-amber-50/50 p-3">
                                            <p className="text-sm font-semibold text-slate-800">
                                                {staffById[pair.staff_id]?.name} · {SHIFT_NAMES[pair.shift]} shift
                                            </p>
                                            <div className="grid gap-3 sm:grid-cols-3">
                                                <Field label="Shift hours *" error={errors[`${pair.key}.shift_hours`]}>
                                                    <select className="input" value={s.shift_hours} onChange={(e) => changeSettings(pair, { shift_hours: Number(e.target.value) })}>
                                                        {[...new Set([...SHIFTS, Number(s.shift_hours)])].sort((a, b) => a - b).map((h) => (
                                                            <option key={h} value={h}>
                                                                {h} hrs
                                                            </option>
                                                        ))}
                                                    </select>
                                                </Field>
                                                <Field label="Staff pay per shift (₹) *" error={errors[`${pair.key}.staff_rate`]}>
                                                    <input type="number" min="0" step="1" className="input" value={s.staff_rate} onChange={(e) => changeSettings(pair, { staff_rate: e.target.value })} required />
                                                </Field>
                                                <Field label="Client charge per shift (₹) *" error={errors[`${pair.key}.client_rate`]}>
                                                    <input type="number" min="0" step="1" className="input" value={s.client_rate} onChange={(e) => changeSettings(pair, { client_rate: e.target.value })} required />
                                                </Field>
                                            </div>
                                            <Toggle checked={!!s.keep_active} onChange={(v) => changeSettings(pair, { keep_active: v })} label="Staff still goes there: keep the assignment active (otherwise it is closed after the last date)" />
                                        </div>
                                    );
                                })}
                            </div>
                        )}

                        <Field label="Reason / note" error={errors.notes}>
                            <input className="input" value={notes} onChange={(e) => setNotes(e.target.value)} placeholder="e.g. Staff went before the assignment was made" />
                        </Field>

                        <p className="text-xs text-slate-500">
                            Each duty is saved as completed with its shift and rates, and waits for your payment approval on the Attendance page. Each staff member gets one notification.
                        </p>
                    </>
                )}
            </form>
        </Modal>
    );
}

/** When the duty ends: start time plus the shift length. */
function endTime(date, startTime, hours) {
    if (!startTime) return '-';
    const d = new Date(`${date}T${startTime}:00`);
    d.setHours(d.getHours() + hours);
    const nextDay = d.getDate() !== new Date(`${date}T00:00:00`).getDate();
    return `${formatTime(d)}${nextDay ? ' (next day)' : ''}`;
}
