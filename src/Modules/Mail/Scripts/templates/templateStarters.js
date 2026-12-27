const starter = (name,subject,heading,text,button) => ({
    name,subject,preheader:'',accent:'#244eaa',text:'',
    blocks:[
        {type:'header',text:heading},
        {type:'text',text},
        ...(button ? [{type:'button',text:button[0],url:button[1]}] : []),
        {type:'footer',text:'{{site.name | Your team}}'},
    ],
});

export const templateStarters = [
    starter('Form notification','New {{form.name | form}} submission','New submission','Reference {{submission.id}}\n\n{{submission.answers}}'),
    starter('Contact acknowledgement','We received your message','Thanks for reaching out','Hi {{name | there}},\n\nYour reference is {{submission.id}}.'),
    starter('Subscription verification','Confirm your subscription','Confirm your email','Please confirm your subscription using the link below.',['Confirm subscription','{{verification_url}}']),
    starter('Welcome','Welcome to {{site.name | our newsletter}}','You’re subscribed','Hi {{name | there}}, welcome to our newsletter.',['Unsubscribe','{{unsubscribe_url}}']),
    starter('Newsletter','News from {{site.name | our team}}','This month’s news','Add your latest updates here.',['Unsubscribe','{{unsubscribe_url}}']),
    starter('Quotation','Your quotation','Quotation details','Hi {{name | there}},\n\nAdd your quotation details here.'),
    starter('Invoice','Your invoice','Invoice details','Hi {{name | there}},\n\nAdd payment details and the invoice reference here.'),
    starter('Password reset','Reset your password','Password reset request','Follow the link to change your password.',['Reset password','{{reset_url}}']),
    starter('Order confirmation','Order confirmed','Thank you for your order','Hi {{name | there}},\n\nAdd the order details here.'),
];
