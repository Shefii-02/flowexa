// "▶ Test flow": try the flow like a customer would, inside the page. Nothing is sent to WhatsApp, saved, or turned into a lead.
import { useEffect, useRef, useState } from 'react'
import { Button, Modal } from '@/components/ui'
import { startTest, stepTest, type TestInput, type TestNode, type TestState } from './testFlow'

export default function TestFlowModal({ nodes, flowName, onClose }: { nodes: TestNode[]; flowName: string; onClose: () => void }) {
  const [state, setState] = useState<TestState>(() => startTest(nodes))
  const [typed, setTyped] = useState('')
  const end = useRef<HTMLDivElement>(null)
  useEffect(() => { end.current?.scrollIntoView({ behavior: 'smooth' }) }, [state.messages.length])

  const send = (input: TestInput) => { setState(s => stepTest(s, nodes, input)); setTyped('') }
  const lastOptions = state.awaiting === 'choice' ? state.messages[state.messages.length - 1]?.options : undefined

  return (
    <Modal open onClose={onClose} title={`Test — ${flowName}`} size="md"
      footer={<><Button variant="secondary" onClick={() => { setState(startTest(nodes)); setTyped('') }}>↺ Start again</Button><Button onClick={onClose}>Close</Button></>}>
      <div className="space-y-3">
        <p className="text-xs text-amber-700 bg-amber-50 border border-amber-100 rounded px-2 py-1.5">Test only — nothing is sent to WhatsApp and no lead or survey answer is saved.</p>

        <div className="bg-[#efeae2] rounded-lg p-3 space-y-2 h-80 overflow-y-auto">
          {state.messages.map((m, i) => m.from === 'note'
            ? <div key={i} className="text-center text-[11px] text-gray-500">{m.text}</div>
            : <div key={i} className={m.from === 'user' ? 'flex justify-end' : 'flex justify-start'}>
                <div className={`max-w-[80%] rounded-lg px-3 py-1.5 text-sm whitespace-pre-wrap shadow-sm ${m.from === 'user' ? 'bg-[#d9fdd3]' : 'bg-white'}`}>{m.text}</div>
              </div>)}
          {state.done && <div className="text-center text-[11px] text-gray-500">— end of flow —</div>}
          <div ref={end} />
        </div>

        {lastOptions && (
          <div className="flex flex-wrap gap-2">
            {lastOptions.map(o => <button key={o.id} className="px-3 py-1.5 text-sm rounded-full border border-brand-300 text-brand-700 bg-white hover:bg-brand-50" onClick={() => send({ replyId: o.id })}>{o.title}</button>)}
          </div>
        )}
        {state.awaiting === 'delay' && <Button size="sm" variant="secondary" onClick={() => send({ skip: true })}>⏭ Skip the wait</Button>}

        {(state.awaiting === 'text' || state.awaiting === 'choice') && (
          <form className="flex gap-2" onSubmit={e => { e.preventDefault(); if (typed.trim()) send({ text: typed }) }}>
            <input className="input flex-1" value={typed} onChange={e => setTyped(e.target.value)} placeholder={state.awaiting === 'text' ? 'Type your answer…' : 'Or type a reply (a number or the option name)…'} />
            <Button type="submit" disabled={!typed.trim()}>Send</Button>
          </form>
        )}
      </div>
    </Modal>
  )
}
