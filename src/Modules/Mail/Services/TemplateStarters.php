<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Services;

/** Built-in designs use the same editable blocks and rendering path as saved templates. */
final class TemplateStarters
{
    /** Synthetic values belong only to the gallery and example preview. */
    public static function examples(): array
    {
        $values = [
            'quote_id'=>'Q-204', 'service'=>'Design review', 'estimate'=>'$850.00', 'expiry'=>'April 30',
            'invoice_id'=>'INV-1024', 'balance'=>'$325.00', 'due_date'=>'April 28',
            'order_id'=>'#1048', 'product'=>'Studio notebook', 'quantity'=>'2', 'price'=>'$24.00', 'total'=>'$48.00',
            'address'=>'24 Garden Street, Portland', 'carrier'=>'Express', 'arrival'=>'April 16', 'tracking'=>'EX-28051',
            'appointment'=>'Design consultation', 'date'=>'April 18', 'time'=>'10:00 AM', 'location'=>'Studio 4, West Hall',
            'event'=>'Spring open studio', 'team'=>'Studio North', 'inviter'=>'Sam Lee', 'role'=>'Editor',
            'start'=>'May 12, 02:00 UTC', 'end'=>'May 12, 04:00 UTC', 'course'=>'Design fundamentals',
        ];
        foreach (['tracking','event','invite','product','survey','course','reset'] as $key) {
            $values[$key . '_url'] = 'https://example.invalid/' . $key;
        }
        return $values;
    }

    public static function gallery(array $sample): array
    {
        $heading = static fn(string $text, string $second) => ['type'=>'header','text'=>$text,'second'=>$second];
        $highlight = static fn(string $text, string $second) => ['type'=>'highlight','text'=>$text,'second'=>$second];
        $body = static fn(string $text) => ['type'=>'text','text'=>$text];
        $pair = static fn(string $text, string $second) => ['type'=>'columns','text'=>$text,'second'=>$second];
        $button = static fn(string $text, string $url) => ['type'=>'button','text'=>$text,'url'=>$url];
        $rule = ['type'=>'divider'];
        $footer = ['type'=>'footer','text'=>'{{site.name | Your team}}'];
        $unsubscribe = $footer + ['second'=>'Unsubscribe','url'=>'{{unsubscribe_url}}'];
        $gallery = [];
        $add = static function (string $category, string $name, string $layout, string $accent, string $subject,
            string $preheader, array $blocks) use (&$gallery, $sample): void {
            $template = compact('name','layout','accent','subject','preheader','blocks') + ['text'=>''];
            $gallery[] = ['category'=>$category,'template'=>$template,'preview'=>EmailTemplate::render($template,$sample)['html']];
        };

        $add('Forms','Form notification','report','#2545ad','New {{form.name | form}} submission','Reference {{submission.id}}',[
            $heading('New submission','{{form.name | Form}}   /   Inbox'),
            $body("Reference {{submission.id}}\n\n{{submission.answers}}"), $footer,
        ]);
        $add('Forms','Contact acknowledgement','letter','#146457','We received your message','Keep this reference for your records.',[
            $heading('Thanks for reaching out','{{site.name | Client services}}'),
            $body("Hi {{name | there}},\n\nYour message is with our team. We’ll reply to this email as soon as we’ve reviewed your request."),
            $highlight('Your reference','{{submission.id}}'),
            $body('Have something to add? Reply here and we’ll keep the conversation together.'), $footer,
        ]);
        $add('Accounts','Subscription verification','centered','#5337aa','Confirm your subscription','One last step to join the mailing list.',[
            $heading('Confirm your email','{{site.name | Newsletter}}   /   Sign-up'),
            $body('Please confirm that you want to receive updates from {{site.name | our team}}.'),
            $button('Confirm subscription','{{verification_url}}'), $rule,
            $body('If you didn’t sign up, ignore this email. We won’t add you to the list.'), $footer,
        ]);
        $add('Newsletters','Welcome','banner','#89234d','Welcome to {{site.name | our newsletter}}','Inside your subscription and what comes next.',[
            $heading('You’re on the list.','{{site.name | Studio news}}   /   Welcome'),
            $body('Hello {{name | there}}, thanks for joining us. Here’s what we’ll send your way.'),
            $pair("Weekly notes\nA practical tip you can use on your next project.","Monthly round-up\nNew releases, workshops and dates for your calendar."),
            $rule, $body('What would you like to hear about first? Reply and tell us.'), $unsubscribe,
        ]);
        $add('Newsletters','Newsletter','editorial','#1c5048','Field notes from {{site.name | our studio}}','In the studio, a material study and an invitation.',[
            $heading('Field notes','{{site.name | The studio}}   /   {{issue | Monthly edition}}') + ['artwork'=>'landscape'],
            $body('{{lead | What makes a notebook lie flat? This month we opened up three bindings to find out how a few stitches change the way a page turns.}}'),
            $pair("01   /   In the studio\n{{story | A closer look at the thread, folds and paper grain in a sewn binding.}}","02   /   On the calendar\n{{event | Visit the studio to try the prototypes at our next open house.}}"),
            $body('Have a question about our process? Reply to this edition.'), $unsubscribe,
        ]);
        $add('Billing','Quotation','ledger','#304467','Quotation {{quote_id | for your project}}','Review the scope, estimate and next steps.',[
            $heading('Project estimate','Quotation   /   {{quote_id | For review}}'),
            $pair('Prepared for','{{name | Client}}'), $pair('Scope','{{service | Project services}}'),
            $highlight('Estimated total','{{estimate | To be agreed}}'), $pair('Valid until','{{expiry | To be agreed}}'),
            $rule, $body('Reply to approve the estimate or request a change to the scope. We’ll confirm the start date with you.'), $footer,
        ]);
        $add('Billing','Invoice','report','#146251','Invoice {{invoice_id | from our team}}','Your balance and payment due date',[
            $heading('Invoice {{invoice_id | summary}}','{{site.name | Accounts}}   /   Billing'),
            $highlight('Amount due','{{balance | See statement}}'),
            $pair('Billed to','{{name | Account holder}}'), $pair('Due date','{{due_date | On receipt}}'),
            $rule, $body('Use the invoice number as your payment reference. If you’ve already paid, thank you.'), $footer,
        ]);
        $add('Accounts','Password reset','centered','#344293','Reset your password','A password change was requested for your account.',[
            $heading('Reset your password','{{site.name | Account}}   /   Security'),
            $body('Hi {{name | there}}, we received a request to reset your password. Use the link below to choose a new one.'),
            $button('Choose a new password','{{reset_url}}'), $rule,
            $body('Didn’t request a reset? You can ignore this email. Your password hasn’t changed.'), $footer,
        ]);
        $add('Orders','Order confirmation','receipt','#924220','Order {{order_id | received}} confirmed','Your receipt and delivery details',[
            $heading('Thank you for your order','Receipt   /   {{order_id | Order received}}'),
            $pair('{{product | Order items}}','{{quantity | 1}} × {{price | See receipt}}'), $rule,
            $highlight('Order total','{{total | See receipt}}'),
            $body("Deliver to {{name | customer}}\n{{address | Your saved address}}"), $footer,
        ]);
        $add('Orders','Shipping update','banner','#104872','Your order is on the way','Track your delivery and see when it will arrive.',[
            $heading('On its way','Shipment   /   {{order_id | Order update}}'),
            $highlight('Expected delivery','{{arrival | To be confirmed}}'),
            $pair("Carrier\n{{carrier | Delivery partner}}","Tracking number\n{{tracking | Pending}}"),
            $button('Track your package','{{tracking_url}}'), $footer,
        ]);
        $add('Events','Appointment reminder','ticket','#12555b','Reminder for {{appointment | your visit}}','Time and location of your appointment',[
            $heading('{{appointment | Upcoming appointment}}','Appointment reminder'),
            $pair("Date\n{{date | See calendar}}","Time\n{{time | See calendar}}"), $rule,
            $highlight('Location','{{location | See booking confirmation}}'),
            $body('Need another time? Reply with your availability and we’ll help you reschedule.'), $footer,
        ]);
        $add('Events','Event invitation','poster','#402060','Join us for {{event | our next event}}','Your invitation and registration link',[
            $heading('{{event | Studio open house}}','You’re invited'),
            $pair("When\n{{date | Date to follow}} · {{time | Time to follow}}","Where\n{{location | Online}}"),
            $body('{{agenda | Meet the makers, explore work in progress and take part in a hands-on demonstration.}}'),
            $button('Reserve a place','{{event_url}}'), $footer,
        ]);
        $add('Support','Support ticket','report','#2f4a71','Support request {{submission.id}}','A new request has been logged.',[
            $heading('Support request','Ticket   /   {{submission.id}}'),
            $pair('Requested by','{{name | Customer}}'), $pair('Contact','{{email}}'),
            $pair('Priority','{{priority | Normal}}'), $rule, $body('{{message | No description supplied}}'), $footer,
        ]);
        $add('Accounts','Team invitation','centered','#116353','Join {{team | our team}}','You have been invited to collaborate.',[
            $heading('Join {{team | the workspace}}','Team invitation'),
            $body('{{inviter | A colleague}} has invited you to collaborate. Accept the invitation to access the shared workspace.'),
            $highlight('Your role','{{role | Member}}'), $button('Accept invitation','{{invite_url}}'), $footer,
        ]);
        $add('Support','Service maintenance','ledger','#804110','Planned maintenance for {{service | our service}}','Service window and expected impact',[
            $heading('Scheduled maintenance','Service notice   /   {{service | System update}}'),
            $pair('Starts','{{start | To be announced}}'), $pair('Ends','{{end | To be announced}}'), $rule,
            $body('{{impact | Some features may be unavailable during this window. Please save your work before maintenance starts.}}'), $footer,
        ]);
        $add('Newsletters','Product launch','editorial','#173751','Introducing {{product | the studio notebook}}','A new notebook for sketches, plans and everyday lists.',[
            $heading('{{product | The studio notebook}}','{{site.name | In the shop}}   /   New release') + ['artwork'=>'tiles'],
            $body('{{description | A notebook that stays open while you work. A stitched spine and uncoated paper give drawings and handwritten notes room to share the page.}}'),
            $pair("Inside\n{{materials | Dotted pages and a pocket for loose notes}}","Finish\n{{finish | Cloth covers in three colours}}"),
            $button('Explore the collection','{{product_url}}'), $unsubscribe,
        ]);
        $add('Support','Feedback request','letter','#883653','How was your experience?','A short survey about your recent visit',[
            $heading('How did we do?','{{site.name | Customer care}}   /   Feedback'),
            $body('Hi {{name | there}}, what worked well on your last visit? Tell us one thing we could do better next time.'),
            $button('Share feedback','{{survey_url}}'), $body('Prefer to write back? Reply directly to this email.'), $footer,
        ]);
        $add('Newsletters','Course digest','editorial','#373f7a','This week in {{course | your course}}','Reading, exercises and the next session',[
            $heading('{{course | Design fundamentals}}','Learning journal   /   {{unit | Weekly guide}}'),
            $pair("01   /   Read\n{{reading | Study how contrast and scale guide the eye across a printed page.}}","02   /   Practice\n{{exercise | Set the same headline three ways using only size and spacing.}}"),
            $highlight('Next session','{{date | Check your calendar}}'), $button('Open course','{{course_url}}'), $unsubscribe,
        ]);
        return $gallery;
    }
}
