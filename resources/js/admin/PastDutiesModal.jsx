import { useEffect, useMemo, useState } from 'react';
import { CalendarPlus, Loader2, Plus, X } from 'lucide-react';
import api, { errorMessage } from '../lib/api';
import useFetch from '../lib/useFetch';
import { daysAgoISO, formatDate, formatTime, shiftLabel, todayISO } from '../lib/format';
import { Field, Modal, Spinner, useToast } from '../components/ui';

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

const startTimeOf = (assignment) => assignment?.shift_start?.slice(0, 5) || '08:00';

let rowKey = 0;
const newRow = (date, assignment = null) => ({ key: ++rowKey, date, assignment_id: assignment ? String(assignment.id) : '', start_time: startTimeOf(assignment) });

/**
 * Fill in duties that were done for this client but never recorded (e.g. the staff went before
 * the assignment was made): pick which staff was there on each date.
 */
export default function PastDutiesModal(props) {
    return props.open ? <PastDutiesForm {...props} /> : null;
}

function PastDutiesForm({ open, onClose, client, onSaved }) {
    const toast = useToast();
    const [range, setRange] = useState({ from: daysAgoISO(5), to: daysAgoISO(1) });
    const { data, loading, error } = useFetch(`/admin/clients/${client.id}/past-duties`, range);
    const [rows, setRows] = useState([]);
    const [fillWith, setFillWith] = useState('');
    const [notes, setNotes] = useState('');
    const [errors, setErrors] = useState({});
    const [saving, setSaving] = useState(false);

    const assignments = data?.assignments || [];
    const byId = useMemo(() => Object.fromEntries(assignments.map((a) => [String(a.id), a])), [assignments]);
    const dutiesByDate = useMemo(() => {
        const map = {};
        (data?.duties || []).forEach((d) => (map[d.duty_date] ||= []).push(d));
        return map;
    }, [data]);

    // One empty row per date whenever the range changes.
    useEffect(() => {
        setRows(datesBetween(range.from, range.to).map((date) => newRow(date)));
        setErrors({});
    }, [range.from, range.to]);

    const setRow = (key, patch) => setRows((list) => list.map((r) => (r.key === key ? { ...r, ...patch } : r)));

    const chooseStaff = (row, assignmentId) => setRow(row.key, { assignment_id: assignmentId, start_time: startTimeOf(byId[assignmentId]) });

    /** Put the chosen staff on every date that has no staff picked and nothing recorded yet. */
    const fillAll = () => {
        if (!fillWith) return;
        setRows((list) => list.map((r) => (r.assignment_id || dutiesByDate[r.date] ? r : { ...r, assignment_id: fillWith, start_time: startTimeOf(byId[fillWith]) })));
    };

    const addRow = (row) => setRows((list) => {
        const i = list.findIndex((r) => r.key === row.key);
        return [...list.slice(0, i + 1), newRow(row.date), ...list.slice(i + 1)];
    });

    const removeRow = (row) => setRows((list) => list.filter((r) => r.key !== row.key));

    const chosen = rows.filter((r) => r.assignment_id);

    const submit = async (e) => {
        e.preventDefault();
        setSaving(true);
        setErrors({});
        try {
            const res = await api.post(`/admin/clients/${client.id}/past-duties`, {
                duties: chosen.map((r) => ({ date: r.date, assignment_id: Number(r.assignment_id), start_time: r.start_time })),
                notes: notes || null,
            });
            toast(`${res.data.created} ${res.data.created === 1 ? 'duty' : 'duties'} added. Approve the payment on the Attendance page.`);
            onSaved?.();
            onClose();
        } catch (err) {
            if (err.response?.status === 422) {
                // Errors come back as "duties.<index>.<field>": point them at the row that was sent.
                const next = {};
                Object.entries(err.response.data.errors).forEach(([field, messages]) => {
                    const match = field.match(/^duties\.(\d+)\./);
                    next[match ? chosen[Number(match[1])]?.key : field] = messages[0];
                });
                setErrors(next);
                toast('Some dates need a fix, see the red notes.', 'error');
            } else toast(errorMessage(err), 'error');
        } finally {
            setSaving(false);
        }
    };

    return (
        <Modal
            open={open}
            onClose={onClose}
            size="lg"
            title="Add past duties"
            subtitle={`Choose which staff was with ${client.name} on each date`}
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
                ) : assignments.length === 0 ? (
                    <p className="rounded-xl bg-amber-50 px-3 py-2 text-sm text-amber-800">
                        No staff is assigned to this client yet. Close this, use <b>Assign staff</b> in the Care team first, then come back here.
                    </p>
                ) : (
                    <>
                        <div className="flex flex-wrap items-end gap-2 rounded-2xl bg-slate-50 p-3">
                            <Field label="Same staff on all empty dates" className="min-w-0 flex-1">
                                <select className="input" value={fillWith} onChange={(e) => setFillWith(e.target.value)}>
                                    <option value="">Select staff</option>
                                    {assignments.map((a) => (
                                        <AssignmentOption key={a.id} assignment={a} />
                                    ))}
                                </select>
                            </Field>
                            <button type="button" className="btn-secondary" onClick={fillAll} disabled={!fillWith}>
                                Fill dates
                            </button>
                        </div>

                        <ul className="divide-y divide-slate-100 rounded-2xl border border-slate-100">
                            {rows.map((row, i) => {
                                const firstOfDate = i === 0 || rows[i - 1].date !== row.date;
                                const recorded = firstOfDate ? dutiesByDate[row.date] : null;
                                const selected = byId[row.assignment_id];
                                return (
                                    <li key={row.key} className="space-y-2 px-3 py-3">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <span className={`w-24 shrink-0 text-sm font-semibold ${firstOfDate ? 'text-slate-800' : 'text-slate-400'}`}>
                                                {formatDate(row.date, { weekday: 'short', year: undefined })}
                                            </span>
                                            <select className="input min-w-0 flex-1 py-2" value={row.assignment_id} onChange={(e) => chooseStaff(row, e.target.value)}>
                                                <option value="">No duty</option>
                                                {assignments.map((a) => (
                                                    <AssignmentOption key={a.id} assignment={a} />
                                                ))}
                                            </select>
                                            <input
                                                type="time"
                                                className="input w-32 py-2"
                                                value={row.start_time}
                                                onChange={(e) => setRow(row.key, { start_time: e.target.value })}
                                                disabled={!row.assignment_id}
                                                title="Duty start time"
                                                required={!!row.assignment_id}
                                            />
                                            {firstOfDate ? (
                                                <button type="button" className="btn-ghost px-2 py-1 text-xs text-brand-700" onClick={() => addRow(row)} title="Another staff on this date (e.g. night shift)">
                                                    <Plus size={14} />
                                                </button>
                                            ) : (
                                                <button type="button" className="btn-ghost px-2 py-1 text-xs text-slate-500" onClick={() => removeRow(row)} title="Remove">
                                                    <X size={14} />
                                                </button>
                                            )}
                                        </div>
                                        {selected && (
                                            <p className="text-xs text-slate-500">
                                                {shiftLabel(selected.shift_hours, selected.shift_type)}, ends {endTime(row, selected)}
                                            </p>
                                        )}
                                        {recorded && (
                                            <p className="text-xs text-emerald-700">
                                                Already recorded: {recorded.map((d) => `${d.staff?.name} (${formatTime(d.clock_in)}${d.clock_out ? ` - ${formatTime(d.clock_out)}` : ', on duty'})`).join(', ')}
                                            </p>
                                        )}
                                        {errors[row.key] && <p className="text-xs font-semibold text-rose-600">{errors[row.key]}</p>}
                                    </li>
                                );
                            })}
                        </ul>

                        <Field label="Reason / note" error={errors.notes}>
                            <input className="input" value={notes} onChange={(e) => setNotes(e.target.value)} placeholder="e.g. Staff went before the assignment was made" />
                        </Field>

                        <p className="text-xs text-slate-500">
                            Each duty is saved as completed with the assignment's shift and rates, and waits for your payment approval on the Attendance page. The staff gets one notification.
                        </p>
                    </>
                )}
            </form>
        </Modal>
    );
}

function AssignmentOption({ assignment: a }) {
    return (
        <option value={a.id}>
            {a.staff?.name}
            {a.shift_hours ? ` · ${shiftLabel(a.shift_hours, a.shift_type, { short: true })}` : ''}
            {a.status === 'closed' ? ` (closed ${formatDate(a.end_date, { year: undefined })})` : ''}
        </option>
    );
}

/** When the duty ends: start time plus the assignment's shift length. */
function endTime(row, assignment) {
    if (!row.start_time) return '-';
    const d = new Date(`${row.date}T${row.start_time}:00`);
    d.setHours(d.getHours() + (assignment.shift_hours || 12));
    const nextDay = d.getDate() !== new Date(`${row.date}T00:00:00`).getDate();
    return `${formatTime(d)}${nextDay ? ' (next day)' : ''}`;
}
