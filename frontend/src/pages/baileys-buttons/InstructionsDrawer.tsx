// "How it works" for Flow Chat Button — a plain-language guide that opens beside the Flows page and the canvas.
import { Drawer } from '@/components/ui'

const Row = ({ icon, name, children }: { icon: string; name: string; children: React.ReactNode }) => (
  <li className="flex gap-3"><span className="text-lg leading-none mt-0.5">{icon}</span><div><b className="text-gray-800">{name}</b><div className="text-gray-600">{children}</div></div></li>
)

export default function InstructionsDrawer({ open, onClose }: { open: boolean; onClose: () => void }) {
  return (
    <Drawer open={open} onClose={onClose} title="How Flow Chat Button works" size="lg">
      <div className="space-y-6 text-sm">
        <section>
          <h3 className="font-semibold text-gray-900 mb-2">1 · The idea</h3>
          <p className="text-gray-600">A flow is a small conversation your linked WhatsApp number runs by itself. The customer types a <b>keyword</b>, your flow replies with buttons or a list, and each choice leads to the next step. Every number has its own flows, surveys and logs — pick the number at the top of the page.</p>
        </section>

        <section>
          <h3 className="font-semibold text-gray-900 mb-2">2 · Set up in four steps</h3>
          <ol className="list-decimal ml-5 space-y-1 text-gray-600">
            <li><b>Button Number</b> → add the number and enter the code in WhatsApp → Linked devices.</li>
            <li><b>Flow Builder</b> → <i>✨ Create sample flows</i> for a working example, or <i>+ New flow</i>.</li>
            <li>Open the flow, add steps, and press <i>▶ Test flow</i> to try it without sending anything.</li>
            <li><i>Activate</i> it. A customer who types one of its keywords starts it.</li>
          </ol>
        </section>

        <section>
          <h3 className="font-semibold text-gray-900 mb-2">3 · Steps and their children</h3>
          <p className="text-gray-600 mb-2">A step is a message. A <b>child</b> step is what happens next: for Buttons and List steps the children are the options the customer can choose; for every other step there is exactly one next step.</p>
          <ul className="space-y-3">
            <Row icon="💬" name="Message">Sends text, then carries straight on to its next step.</Row>
            <Row icon="🔘" name="Buttons">Up to <b>3</b> reply buttons (labels up to 20 characters). Each option you add is a child step.</Row>
            <Row icon="📋" name="List">Up to <b>10</b> rows (labels up to 24 characters), for longer menus.</Row>
            <Row icon="🖼️" name="Media">An image, video or document from a public <b>https</b> link, with an optional caption.</Row>
            <Row icon="⏱️" name="Delay">Waits the given seconds, then continues with the next step.</Row>
            <Row icon="✍️" name="Ask">Asks a question and keeps the typed answer under the name you give (for example <code>name</code>). Use it later as <code>{'{name}'}</code> in a message.</Row>
          </ul>
          <p className="text-gray-500 mt-2">A flow can have up to <b>30 steps</b> (your plan admin can raise this).</p>
        </section>

        <section>
          <h3 className="font-semibold text-gray-900 mb-2">4 · Good to know</h3>
          <ul className="list-disc ml-5 space-y-1 text-gray-600">
            <li><b>Keywords</b> match the whole message, ignoring capital letters, so "Hello" only starts a flow whose keyword is exactly "hello". Two active flows on the same number shouldn't share a keyword.</li>
            <li><b>Any first message</b>: choose this on one flow per number and it answers every customer message that matches no keyword — a welcome or main menu — once a day per customer.</li>
            <li>If the customer's WhatsApp can't show buttons, they get a numbered list ("1. Today") and can reply with the number.</li>
            <li>A customer who types the keyword again starts the flow over. A conversation left alone for 24 hours is closed.</li>
            <li><b>Surveys</b> ask one question per message and save every answer; open <i>Responses</i> to read them.</li>
            <li><b>Webhook Log</b> shows every message the number received and what was done with it; <b>Activity Log</b> shows what you and your team changed.</li>
            <li>This is an unofficial connection: keep message volumes modest and don't message people who haven't contacted you.</li>
          </ul>
        </section>
      </div>
    </Drawer>
  )
}
