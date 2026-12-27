import{i,n,t}from"./tablemakerPkComponents-CfpW5DJx.js";import{c,d,h,l,o,p,s}from"./directive-Bs6FmhHa.js";import{h as u}from"./animate-with-class-CjTZI0NU-wdIIVlVF.js";import{b,c as r,f,g,h as a,l as m,o as _,s as e,v,x,y}from"./icons-k1pvx6yX-BtMSiOLp.js";var S=customElements;if(!S.__pkSafeDefine){let i=S.define.bind(S);S.define=((n,t,c)=>{S.get(n)||i(n,t,c)}),S.__pkSafeDefine=!0}var C=class extends s{constructor(...i){super(...i),this.icon=``,this.name=``,this.unsubscribeRegistry=null}static{this.styles=h`
        :host {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex: none;
            /* Square em box + slight baseline nudge for inline text. Flex
             * parents (e.g. button slots) should zero vertical-align. */
            width: 1em;
            height: 1em;
            line-height: 1;
            vertical-align: -0.125em;
        }

        svg {
            display: block;
            width: 100%;
            height: 100%;
            fill: currentColor;
            /* Allow intentional path overhang past the icon canvas. */
            overflow: visible;
        }
    `}connectedCallback(){super.connectedCallback(),this.unsubscribeRegistry=m(()=>{this.requestUpdate()})}disconnectedCallback(){this.unsubscribeRegistry?.(),this.unsubscribeRegistry=null,super.disconnectedCallback()}render(){let i=e(this.icon||this.name);return i?p`${u(_(i,{title:this.label}))}`:d}};c([o()],C.prototype,`icon`,void 0),c([o()],C.prototype,`name`,void 0),c([o()],C.prototype,`label`,void 0),C=c([l(`pk-icon`)],C),r({check:f,ellipsis:a,gear:g,plus:v,table:y,trash:b,xmark:x});var w=[i,n,C],T=!1;await async function(){if(!T){for(let i of w)if(typeof i!=`function`)throw Error(`Table Maker Plugin Kit constructor missing from bundle`);await Promise.all(t.map(i=>customElements.whenDefined(i))),T=!0}}();
//# sourceMappingURL=pluginKit-BdqcZ9bC.js.map